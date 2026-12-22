<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Leaf\Billing\Seev;
use Leaf\Billing\Seev\Exception;
use Leaf\Billing\Seev\Payment;
use Leaf\Billing\Seev\Provider;

/**
 * A provider whose requests are answered from a queue and recorded
 */
function seevProvider(array $responses, array &$history, array $config = ['secrets.secretKey' => 'sk_test_key']): Provider
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));

    return new Provider(array_merge($config, [
        'client' => new Client(['handler' => $stack, 'base_uri' => Provider::BASE_URL]),
    ]));
}

function seevJson(int $status, array $body): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
}

describe('creating a checkout', function () {
    test('the body, key and idempotency key are sent to the payments route', function () {
        $history = [];
        $provider = seevProvider([
            seevJson(201, ['success' => true, 'data' => [
                'reference' => 'PAY-20260718-abc',
                'checkout_url' => 'https://pay.seevplus.com/PAY-20260718-abc',
                'status' => 'pending',
                'amount' => 10000,
                'currency' => 'GHS',
                'env' => 'sandbox',
                'channels' => ['mobile_money'],
                'expires_at' => '2026-07-18T21:08:46Z',
            ]]),
        ], $history);

        $payment = $provider->payments()->create(['type' => 'checkout', 'amount' => 10000], 'order_1');
        $request = $history[0]['request'];

        expect($request->getMethod())->toBe('POST');
        expect((string) $request->getUri())->toBe('https://api.seevplus.com/api/v1/developer/payments');
        expect($request->getHeaderLine('Authorization'))->toBe('Bearer sk_test_key');
        expect($request->getHeaderLine('Idempotency-Key'))->toBe('order_1');
        expect($request->getHeaderLine('Content-Type'))->toBe('application/json');
        expect(json_decode((string) $request->getBody(), true))->toBe(['type' => 'checkout', 'amount' => 10000]);

        expect($payment->id)->toBe('PAY-20260718-abc');
        expect($payment->url)->toBe('https://pay.seevplus.com/PAY-20260718-abc');
        expect($payment->status)->toBe('open');
        expect($payment->payment_status)->toBe('unpaid');
        expect($payment->isSandbox())->toBeTrue();
    });

    test('no idempotency header is sent without a key', function () {
        $history = [];
        $provider = seevProvider([seevJson(201, ['data' => ['reference' => 'PAY-1']])], $history);

        $provider->payments()->create(['amount' => 100]);

        expect($history[0]['request']->hasHeader('Idempotency-Key'))->toBeFalse();
    });

    test('a refusal throws with the message and status from Seev', function () {
        $history = [];
        $provider = seevProvider([
            seevJson(403, ['error' => 'payments are paused for this business', 'message' => 'payments are paused for this business']),
        ], $history);

        try {
            $provider->payments()->create(['amount' => 100]);
            $thrown = null;
        } catch (Exception $exception) {
            $thrown = $exception;
        }

        expect($thrown)->toBeInstanceOf(Exception::class);
        expect($thrown->getMessage())->toBe('payments are paused for this business');
        expect($thrown->status())->toBe(403);
    });

    test('an answer that is not JSON throws', function () {
        $history = [];
        $provider = seevProvider([new Response(502, [], '<html>Bad gateway</html>')], $history);

        expect(fn () => $provider->payments()->create(['amount' => 100]))->toThrow(Exception::class, 'Seev did not answer.');
    });

    test('a request is never sent without a secret key', function () {
        $history = [];
        $provider = seevProvider([seevJson(201, ['data' => []])], $history, []);

        expect(fn () => $provider->payments()->create(['amount' => 100]))->toThrow(Exception::class);
        expect($history)->toBe([]);
    });
});

describe('reading a session', function () {
    test('the lookup sends no key and encodes the reference', function () {
        $history = [];
        $provider = seevProvider([seevJson(200, ['data' => ['reference' => 'PAY-1', 'status' => 'completed']])], $history);

        $provider->payments()->get('PAY-1/../../subscriptions?x=1');
        $request = $history[0]['request'];

        expect($request->getMethod())->toBe('GET');
        expect($request->hasHeader('Authorization'))->toBeFalse();
        expect($request->getUri()->getPath())->toBe('/api/v1/developer/payments/PAY-1%2F..%2F..%2Fsubscriptions%3Fx%3D1');
        expect($request->getUri()->getQuery())->toBe('');
    });

    test('completed and success are paid', function () {
        foreach (['completed', 'success', 'COMPLETED'] as $status) {
            $payment = new Payment(['reference' => 'PAY-1', 'status' => $status]);

            expect($payment->payment_status)->toBe('paid');
            expect($payment->status)->toBe('completed');
        }
    });

    test('pending and unknown statuses are open and unpaid', function () {
        foreach (['pending', 'processing', ''] as $status) {
            $payment = new Payment(['reference' => 'PAY-1', 'status' => $status]);

            expect($payment->payment_status)->toBe('unpaid');
            expect($payment->status)->toBe('open');
        }
    });

    test('failed and cancelled are closed and unpaid', function () {
        foreach (['failed', 'cancelled', 'canceled', 'declined', 'expired'] as $status) {
            $payment = new Payment(['reference' => 'PAY-1', 'status' => $status]);

            expect($payment->payment_status)->toBe('unpaid');
            expect($payment->status)->toBe('expired');
        }
    });

    test('paid() needs the status, the amount and the currency to match', function () {
        $session = ['reference' => 'PAY-1', 'status' => 'completed', 'amount' => 10000, 'final_amount' => 10000, 'currency' => 'GHS'];

        expect((new Payment($session))->paid(10000))->toBeTrue();
        expect((new Payment($session))->paid(10000, 'ghs'))->toBeTrue();
        expect((new Payment($session))->paid(20000))->toBeFalse();
        expect((new Payment($session))->paid(10000, 'USD'))->toBeFalse();
        expect((new Payment(array_merge($session, ['final_amount' => 100])))->paid(10000))->toBeFalse();
        expect((new Payment(array_merge($session, ['status' => 'pending'])))->paid(10000))->toBeFalse();
    });

    test('a subscription cycle carries its subscription id', function () {
        $payment = new Payment(['reference' => 'PAY-1', 'meta' => ['subscriptionId' => 'sub_1', 'seev_environment' => 'production']]);

        expect($payment->subscription)->toBe('sub_1');
        expect($payment->env)->toBe('production');
        expect((new Payment(['reference' => 'PAY-2']))->subscription)->toBeNull();
    });
});

describe('checking who a session belongs to', function () {
    $session = fn (array $meta, ?string $env = 'production') => new Payment([
        'reference' => 'PAY-1',
        'status' => 'completed',
        'env' => $env,
        'meta' => $meta,
    ]);

    test('a session from this business is accepted', function () use ($session) {
        expect(Seev::owns($session(['organizationId' => 'org_mine']), 'org_mine', 'production'))->toBeTrue();
        expect(Seev::owns($session(['organizationId' => 'org_mine']), 'org_mine'))->toBeTrue();
    });

    test('a paid session from another business is refused', function () use ($session) {
        expect(Seev::owns($session(['organizationId' => 'org_theirs']), 'org_mine', 'production'))->toBeFalse();
    });

    test('a sandbox session is refused by a production app', function () use ($session) {
        expect(Seev::owns($session(['organizationId' => 'org_mine'], 'sandbox'), 'org_mine', 'production'))->toBeFalse();
    });

    test('a session with no business on it is refused', function () use ($session) {
        expect(Seev::owns($session([]), 'org_mine'))->toBeFalse();
        expect(Seev::owns($session(['organizationId' => ['org_mine']]), 'org_mine'))->toBeFalse();
    });

    test('nothing is accepted before the business is known', function () use ($session) {
        expect(Seev::owns($session(['organizationId' => 'org_mine']), null))->toBeFalse();
        expect(Seev::owns($session(['organizationId' => '']), ''))->toBeFalse();
    });
});

describe('subscriptions', function () {
    test('create posts to the subscriptions route and returns the bare answer', function () {
        $history = [];
        $provider = seevProvider([
            seevJson(201, [
                'id' => '68c1f4a1c3b5d2a91f0e7742',
                'status' => 'pending',
                'checkout_url' => 'https://pay.seevplus.com/PAY-20261103-abc',
                'pay_url' => 'https://api.seevplus.com/api/public/subscriptions/token',
            ]),
        ], $history);

        $subscription = $provider->subscriptions()->create(['amount' => 5000, 'interval' => 'month'], 'signup_1');
        $request = $history[0]['request'];

        expect((string) $request->getUri())->toBe('https://api.seevplus.com/api/v1/developer/subscriptions');
        expect($request->getHeaderLine('Authorization'))->toBe('Bearer sk_test_key');
        expect($request->getHeaderLine('Idempotency-Key'))->toBe('signup_1');
        expect($subscription['id'])->toBe('68c1f4a1c3b5d2a91f0e7742');
        expect(Seev::referenceFromUrl($subscription['checkout_url']))->toBe('PAY-20261103-abc');
    });

    test('cancel posts to the cancel route', function () {
        $history = [];
        $provider = seevProvider([seevJson(200, ['id' => 'sub_1', 'status' => 'cancelled'])], $history);

        $provider->subscriptions()->cancel('sub_1', 'moved to yearly');
        $request = $history[0]['request'];

        expect($request->getMethod())->toBe('POST');
        expect($request->getUri()->getPath())->toBe('/api/v1/developer/subscriptions/sub_1/cancel');
        expect(json_decode((string) $request->getBody(), true))->toBe(['reason' => 'moved to yearly']);
    });

    test('Seev statuses map onto Leaf Billing statuses', function () {
        expect(Seev::subscriptionStatus('active'))->toBe('active');
        expect(Seev::subscriptionStatus('past_due'))->toBe('past_due');
        expect(Seev::subscriptionStatus('pending'))->toBe('incomplete');
        expect(Seev::subscriptionStatus('cancelled'))->toBe('cancelled');
        expect(Seev::subscriptionStatus('completed'))->toBe('cancelled');
        expect(Seev::subscriptionStatus('something-new'))->toBe('cancelled');
    });

    test('a link with no path has no reference', function () {
        expect(Seev::referenceFromUrl(''))->toBeNull();
        expect(Seev::referenceFromUrl('https://pay.seevplus.com'))->toBeNull();
        expect(Seev::referenceFromUrl('https://pay.seevplus.com/PAY-1?x=1'))->toBe('PAY-1');
    });
});

describe('tiers', function () {
    test('each period price becomes its own tier in pesewas', function () {
        $prices = Seev::tierPrices([
            ['name' => 'Starter Plan', 'price.monthly' => 19.99, 'price.yearly' => 200, 'price.weekly' => 5],
        ]);

        expect(array_keys($prices))->toBe(['starter-plan-weekly', 'starter-plan-monthly', 'starter-plan-yearly']);
        expect($prices['starter-plan-monthly']['amount'])->toBe(1999);
        expect($prices['starter-plan-monthly']['price'])->toBe(19.99);
        expect($prices['starter-plan-monthly']['billingPeriod'])->toBe('monthly');
        expect($prices['starter-plan-weekly']['price'])->toBe(5);
        expect($prices['starter-plan-yearly']['amount'])->toBe(20000);
    });

    test('a single price is a one-time tier', function () {
        $prices = Seev::tierPrices([['name' => 'Lifetime', 'price' => 500]]);

        expect($prices['lifetime']['billingPeriod'])->toBe('one-time');
        expect($prices['lifetime']['amount'])->toBe(50000);
    });

    test('every billing period maps to a Seev interval', function () {
        expect(Seev::INTERVALS)->toBe(['daily' => 'day', 'weekly' => 'week', 'monthly' => 'month', 'yearly' => 'year']);
    });
});

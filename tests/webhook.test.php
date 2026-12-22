<?php

declare(strict_types=1);

use Leaf\Billing\Seev;

const SEEV_SECRET = '3Qk9vT2mYb1sJ7pR0aZ4xLd8HcN6fUeW2gK5nB1oQ3s';
const SEEV_PAYLOAD = '{"id":"evt_1","event":"payment.succeeded","env":"production","createdAt":"2026-07-18T21:09:12Z","data":{"transaction":{"id":"tx_1","amount":100,"currency":"GHS","status":"completed","reference":"PAY-1"}}}';
const SEEV_NOW = 1760270400;

function seevSignature(string $payload, string $secret, int $time): string
{
    return 'v1=' . hash_hmac('sha256', $time . '.' . $payload, $secret);
}

function seevHeaders(string $payload = SEEV_PAYLOAD, string $secret = SEEV_SECRET, int $time = SEEV_NOW): array
{
    return [
        'timestamp' => (string) $time,
        'signature' => seevSignature($payload, $secret, $time),
    ];
}

describe('verifying a webhook', function () {
    test('a signature made with the signing secret is accepted', function () {
        expect(Seev::verifyWebhook(SEEV_PAYLOAD, seevHeaders(), ['secrets.webhook' => SEEV_SECRET], SEEV_NOW))->toBeTrue();
    });

    test('a signature made with another secret is rejected', function () {
        $headers = seevHeaders(SEEV_PAYLOAD, 'some-other-secret');

        expect(Seev::verifyWebhook(SEEV_PAYLOAD, $headers, ['secrets.webhook' => SEEV_SECRET], SEEV_NOW))->toBeFalse();
    });

    test('a changed body is rejected', function () {
        $changed = str_replace('"amount":100', '"amount":900', SEEV_PAYLOAD);

        expect(Seev::verifyWebhook($changed, seevHeaders(), ['secrets.webhook' => SEEV_SECRET], SEEV_NOW))->toBeFalse();
    });

    test('a changed timestamp is rejected', function () {
        $headers = seevHeaders();
        $headers['timestamp'] = (string) (SEEV_NOW + 1);

        expect(Seev::verifyWebhook(SEEV_PAYLOAD, $headers, ['secrets.webhook' => SEEV_SECRET], SEEV_NOW))->toBeFalse();
    });

    test('a request older than five minutes is rejected', function () {
        $headers = seevHeaders(SEEV_PAYLOAD, SEEV_SECRET, SEEV_NOW - 301);

        expect(Seev::verifyWebhook(SEEV_PAYLOAD, $headers, ['secrets.webhook' => SEEV_SECRET], SEEV_NOW))->toBeFalse();
    });

    test('a request from five minutes ahead is rejected', function () {
        $headers = seevHeaders(SEEV_PAYLOAD, SEEV_SECRET, SEEV_NOW + 301);

        expect(Seev::verifyWebhook(SEEV_PAYLOAD, $headers, ['secrets.webhook' => SEEV_SECRET], SEEV_NOW))->toBeFalse();
    });

    test('a request inside the window is accepted', function () {
        $headers = seevHeaders(SEEV_PAYLOAD, SEEV_SECRET, SEEV_NOW - 299);

        expect(Seev::verifyWebhook(SEEV_PAYLOAD, $headers, ['secrets.webhook' => SEEV_SECRET], SEEV_NOW))->toBeTrue();
    });

    test('missing headers are rejected', function () {
        $connection = ['secrets.webhook' => SEEV_SECRET];

        expect(Seev::verifyWebhook(SEEV_PAYLOAD, [], $connection, SEEV_NOW))->toBeFalse();
        expect(Seev::verifyWebhook(SEEV_PAYLOAD, ['timestamp' => (string) SEEV_NOW], $connection, SEEV_NOW))->toBeFalse();
        expect(Seev::verifyWebhook(SEEV_PAYLOAD, ['timestamp' => (string) SEEV_NOW, 'signature' => ''], $connection, SEEV_NOW))->toBeFalse();
        expect(Seev::verifyWebhook(SEEV_PAYLOAD, ['signature' => seevSignature(SEEV_PAYLOAD, SEEV_SECRET, SEEV_NOW)], $connection, SEEV_NOW))->toBeFalse();
    });

    test('a timestamp that is not a number is rejected', function () {
        $headers = ['timestamp' => 'now', 'signature' => 'v1=' . hash_hmac('sha256', 'now.' . SEEV_PAYLOAD, SEEV_SECRET)];

        expect(Seev::verifyWebhook(SEEV_PAYLOAD, $headers, ['secrets.webhook' => SEEV_SECRET], SEEV_NOW))->toBeFalse();
    });

    test('nothing is accepted when no secret is set', function () {
        $headers = seevHeaders(SEEV_PAYLOAD, '');

        expect(Seev::verifyWebhook(SEEV_PAYLOAD, $headers, [], SEEV_NOW))->toBeFalse();
        expect(Seev::verifyWebhook(SEEV_PAYLOAD, $headers, ['secrets.webhook' => ''], SEEV_NOW))->toBeFalse();
        expect(Seev::verifyWebhook(SEEV_PAYLOAD, $headers, ['secrets.webhook' => null], SEEV_NOW))->toBeFalse();
    });

    test('the digest must carry the v1 prefix', function () {
        $headers = seevHeaders();
        $headers['signature'] = substr($headers['signature'], 3);

        expect(Seev::verifyWebhook(SEEV_PAYLOAD, $headers, ['secrets.webhook' => SEEV_SECRET], SEEV_NOW))->toBeFalse();
    });

    test('a list of secrets covers sandbox and production endpoints', function () {
        $connection = ['secrets.webhook' => ['sandbox-secret', SEEV_SECRET]];

        expect(Seev::verifyWebhook(SEEV_PAYLOAD, seevHeaders(), $connection, SEEV_NOW))->toBeTrue();
        expect(Seev::verifyWebhook(SEEV_PAYLOAD, seevHeaders(SEEV_PAYLOAD, 'sandbox-secret'), $connection, SEEV_NOW))->toBeTrue();
        expect(Seev::verifyWebhook(SEEV_PAYLOAD, seevHeaders(SEEV_PAYLOAD, 'neither'), $connection, SEEV_NOW))->toBeFalse();
    });

    test('the current-secret header is checked while a secret is being replaced', function () {
        $headers = [
            'timestamp' => (string) SEEV_NOW,
            'signature' => seevSignature(SEEV_PAYLOAD, 'old-secret', SEEV_NOW),
            'signature-current' => seevSignature(SEEV_PAYLOAD, SEEV_SECRET, SEEV_NOW),
        ];

        expect(Seev::verifyWebhook(SEEV_PAYLOAD, $headers, ['secrets.webhook' => SEEV_SECRET], SEEV_NOW))->toBeTrue();
        expect(Seev::verifyWebhook(SEEV_PAYLOAD, $headers, ['secrets.webhook' => 'old-secret'], SEEV_NOW))->toBeTrue();
    });
});

describe('reading a webhook', function () {
    test('a payment event becomes data.object with the developer meta', function () {
        $payload = json_decode(SEEV_PAYLOAD, true);
        $payload['data']['transaction']['metadata'] = [
            'developer' => ['order' => 'order_1', 'leaf_user' => 7],
            'customerName' => 'Ama Mensah',
        ];

        $event = Seev::normalizeEvent($payload);

        expect($event['type'])->toBe('payment.succeeded');
        expect($event['id'])->toBe('evt_1');
        expect($event['env'])->toBe('production');
        expect($event['reference'])->toBe('PAY-1');
        expect($event['created'])->toBe(strtotime('2026-07-18T21:09:12Z'));
        expect($event['data']['object']['status'])->toBe('completed');
        expect($event['data']['object']['metadata'])->toBe(['order' => 'order_1', 'leaf_user' => 7, 'user_id' => 7]);
    });

    test('the webhook amount in cedis is also given in pesewas', function () {
        $payload = json_decode(SEEV_PAYLOAD, true);
        $payload['data']['transaction']['amount'] = 19.99;

        expect(Seev::normalizeEvent($payload)['data']['object']['amount_minor'])->toBe(1999);
    });

    test('a subscription event becomes data.object with its cycle and pay link', function () {
        $event = Seev::normalizeEvent([
            'event' => 'subscription.payment_due',
            'env' => 'production',
            'createdAt' => '2026-11-03T08:00:00Z',
            'data' => [
                'subscription' => [
                    'id' => '68c1f4a1c3b5d2a91f0e7742',
                    'status' => 'active',
                    'metadata' => ['tier_id' => 'starter-monthly', 'leaf_user' => 3],
                ],
                'cycle' => ['number' => 2, 'status' => 'pending'],
                'pay_url' => 'https://api.seevplus.com/api/public/subscriptions/token',
            ],
        ], 'evt_header');

        expect($event['type'])->toBe('subscription.payment_due');
        expect($event['id'])->toBe('evt_header');
        expect($event['reference'])->toBe('68c1f4a1c3b5d2a91f0e7742');
        expect($event['data']['object']['id'])->toBe('68c1f4a1c3b5d2a91f0e7742');
        expect($event['data']['object']['cycle']['number'])->toBe(2);
        expect($event['data']['object']['pay_url'])->toBe('https://api.seevplus.com/api/public/subscriptions/token');
        expect($event['data']['object']['metadata']['user_id'])->toBe(3);
    });

    test('an event with no data still has an object', function () {
        $event = Seev::normalizeEvent(['event' => 'payment.failed']);

        expect($event['data']['object'])->toBe(['metadata' => []]);
        expect($event['id'])->toBeNull();
        expect($event['created'])->toBeNull();
    });
});

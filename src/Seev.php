<?php

namespace Leaf\Billing;

use Leaf\Billing\Seev\Payment;
use Leaf\Billing\Seev\Provider;

/**
 * Leaf Billing Seev
 * -----------
 * Seev provider for Leaf Billing: mobile money, USSD and USDC payments in
 * Ghana through SeevPlus (seevplus.com).
 */
class Seev implements BillingProvider
{
    /**
     * How far a signed timestamp may be from the server's clock, in seconds
     */
    public const WEBHOOK_TOLERANCE = 300;

    /**
     * Billing periods and the Seev interval each one maps to
     */
    public const INTERVALS = [
        'daily' => 'day',
        'weekly' => 'week',
        'monthly' => 'month',
        'yearly' => 'year',
    ];

    /**
     * Config for billing
     */
    protected $config = [];

    /**
     * Seev API client
     */
    protected Provider $provider;

    /**
     * Tiers built from the billing config
     */
    protected ?array $tiers = null;

    /**
     * Errors caught during operations
     */
    protected array $errors = [];

    public function __construct($billingSettings = [])
    {
        $this->config = $billingSettings;
        $this->provider = new Provider($billingSettings['connection'] ?? []);
    }

    /**
     * @inheritDoc
     *
     * Seev has no plans to create: tiers live in your billing config and
     * the price is sent with each subscription.
     */
    public function initialize(): bool
    {
        $this->tiers = null;
        $this->tiers();

        return true;
    }

    /**
     * @inheritDoc
     *
     * Seev keeps no customer records, so there is nothing to fetch.
     */
    public function customer(): ?Customer
    {
        return null;
    }

    /**
     * @inheritDoc
     */
    public function updateCustomer(string $customerId): void
    {
        // Seev has no customer ids to keep
    }

    /**
     * @inheritDoc
     */
    public function createCustomer(?array $data = null): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     *
     * `amount` is in pesewas, so 10000 is GH₵100.00. Pass `name` and `email`
     * for the payer, or leave them out to use the signed-in user. Seev asks
     * for the details your customer really gave you, never placeholders.
     */
    public function charge(array $data): Session
    {
        $user = $this->user();
        $recipient = array_filter([
            'name' => $data['name'] ?? ($user['name'] ?? null),
            'email' => $data['email'] ?? $data['customer'] ?? ($user['email'] ?? null),
            'phone' => $data['phone'] ?? null,
        ]);

        $metadata = $data['metadata'] ?? [];

        // Seev writes its own `user_id` into meta, so the Leaf user travels
        // under a name of its own
        if ($user && !isset($metadata['leaf_user'])) {
            $metadata['leaf_user'] = $user['id'] ?? null;
        }

        $body = array_merge([
            'type' => 'checkout',
            'currency' => strtoupper($data['currency'] ?? $this->currency()),
            'recipient' => $recipient,
            'redirect_url' => $data['url'] ?? $this->callbackUrl(),
            'meta' => $metadata,
        ], $data['_seev'] ?? []);

        if (isset($data['items'])) {
            $body['items'] = $data['items'];
        } else {
            $body['amount'] = (int) $data['amount'];
        }

        if (isset($data['channels'])) {
            $body['channels'] = $data['channels'];
        }

        $payment = $this->provider->payments()->create($body, $data['idempotencyKey'] ?? null);

        $this->rememberAccount($payment->id);

        return new Session($payment);
    }

    /**
     * @inheritDoc
     *
     * Seev takes nothing automatically. The customer pays the first cycle
     * at checkout, and for every later cycle Seev sends them an email and
     * SMS with a link they approve on their phone.
     */
    public function subscribe(array $data): Session
    {
        $user = auth()->user();
        $tier = $this->findTier($data);

        if (!$tier || !isset(static::INTERVALS[$tier['billingPeriod'] ?? ''])) {
            throw new \Exception('Seev subscriptions need a tier with a daily, weekly, monthly or yearly price.');
        }

        $customer = array_filter([
            'name' => mb_substr((string) ($data['customer']['name'] ?? $user->name ?? ''), 0, 80),
            'email' => $data['customer']['email'] ?? $user->email ?? null,
            // a Ghana mobile number. Seev refuses anything else.
            'phone' => $data['customer']['phone'] ?? null,
        ]);

        $body = array_filter([
            'amount' => $tier['amount'],
            'currency' => 'GHS',
            'interval' => static::INTERVALS[$tier['billingPeriod']],
            'interval_count' => 1,
            // customers see this in every payment request
            'description' => mb_substr((string) ($data['description'] ?? static::description($tier['name'])), 0, 100),
            'customer' => $customer,
            'total_cycles' => $data['cycles'] ?? null,
            'redirect_url' => static::secureUrl($data['urls']['success'] ?? $this->callbackUrl()),
            'metadata' => array_merge([
                'tier' => $tier['name'],
                'tier_id' => $tier['id'],
                'leaf_user' => $user->id,
            ], $data['metadata'] ?? []),
        ]);

        $subscription = $this->provider->subscriptions()->create($body, $data['idempotencyKey'] ?? null);

        // the first cycle's checkout is an ordinary payment session, and its
        // reference is the last part of the checkout link
        $checkoutUrl = (string) ($subscription['checkout_url'] ?? '');
        $reference = static::referenceFromUrl($checkoutUrl) ?? $subscription['id'];

        $session = new Session(new Payment([
            'reference' => $reference,
            'checkout_url' => $checkoutUrl ?: ($subscription['pay_url'] ?? ''),
            'status' => 'pending',
            'amount' => $subscription['amount'] ?? $tier['amount'],
            'currency' => $subscription['currency'] ?? 'GHS',
            'env' => $subscription['env'] ?? null,
            'recipient' => $customer,
            'redirect_url' => $subscription['redirect_url'] ?? null,
            'meta' => array_merge($body['metadata'], ['subscriptionId' => $subscription['id']]),
        ]));

        if ($checkoutUrl) {
            $this->rememberAccount($reference);
        }

        // a returning customer whose old subscription is cancelled gets a
        // fresh row. Only an in-flight or live subscription reuses its row.
        $current = $user->subscriptions()
            ->where('status', '!=', Subscription::STATUS_CANCELLED)
            ->first();

        $row = [
            'name' => $tier['name'],
            'plan_id' => $tier['id'],
            'payment_session_id' => $session->id,
            'subscription_id' => $subscription['id'],
            'status' => Subscription::STATUS_INCOMPLETE,
            'start_date' => tick()->format('YYYY-MM-DD HH:mm:ss'),
            'end_date' => tick()->add(1, rtrim($tier['billingPeriod'], 'ly'))->format('YYYY-MM-DD HH:mm:ss'),
            'trial_ends_at' => null,
        ];

        if ($current && $current['status'] === Subscription::STATUS_INCOMPLETE) {
            db()->update('subscriptions')->params($row)->where('id', $current['id'])->execute();
        } elseif (!$current) {
            $originalTimeStampsConfig = \Leaf\Auth\Config::get('timestamps');

            \Leaf\Auth\Config::set(['timestamps' => false]);

            $user->subscriptions()->create($row);

            \Leaf\Auth\Config::set(['timestamps' => $originalTimeStampsConfig]);
        }

        return $session;
    }

    /**
     * @inheritDoc
     *
     * Seev fixes a subscription's price when it starts. To move a customer
     * to another tier, cancel the subscription and call subscribe() again,
     * which sends them to checkout for the new price.
     */
    public function changeSubscription(array $data): bool
    {
        $this->errors[] = 'Seev cannot change a subscription in place. Cancel it, then subscribe to the new tier.';

        return false;
    }

    /**
     * @inheritDoc
     *
     * Seev stops sending payment requests straight away. The customer has
     * paid for the current period already, and the `subscription.cancelled`
     * webhook keeps their access until it ends.
     */
    public function cancelSubscription(string $id, bool $atPeriodEnd = true): bool
    {
        try {
            $this->provider->subscriptions()->cancel($id);
        } catch (\Throwable $th) {
            $this->errors[] = $th->getMessage();

            return false;
        }

        return true;
    }

    /**
     * @inheritDoc
     *
     * A cancelled Seev subscription cannot be started again. Call
     * subscribe() for a new one.
     */
    public function resumeSubscription(string $id): bool
    {
        $this->errors[] = 'Seev cannot resume a cancelled subscription. Subscribe again to start a new one.';

        return false;
    }

    /**
     * @inheritDoc
     *
     * Seev has no hosted billing page. Customers pay or stop a subscription
     * from the link in each payment request.
     */
    public function portal(?string $returnUrl = null): ?string
    {
        return null;
    }

    /**
     * @inheritDoc
     *
     * Seev's lookup route takes no key, so a reference alone proves nothing.
     * A session is only returned here when Seev's own record says it was
     * made by your business, in the same environment as your key.
     */
    public function session(string $id): ?Session
    {
        try {
            $payment = $this->provider->payments()->get($id);
        } catch (\Throwable $th) {
            $this->errors[] = $th->getMessage();

            return null;
        }

        $account = $this->account();

        if (!$account['organization']) {
            $this->errors[] = 'Seev business is not known yet. Set SEEV_ORGANIZATION_ID, or take a payment from this app first.';

            return null;
        }

        if (!static::owns($payment, $account['organization'], $account['env'])) {
            $this->errors[] = 'This payment was not made for this business.';

            return null;
        }

        return new Session($payment);
    }

    /**
     * Bring a subscription's row up to date with Seev. Seev sends no event
     * when a later cycle is paid, so call this when you need the current
     * state, for example when a past due customer comes back.
     *
     * @param string $id The Seev subscription id
     * @return array|null The subscription as Seev has it
     */
    public function refresh(string $id): ?array
    {
        try {
            $subscription = $this->provider->subscriptions()->get($id);
        } catch (\Throwable $th) {
            $this->errors[] = $th->getMessage();

            return null;
        }

        $params = ['status' => static::subscriptionStatus((string) ($subscription['status'] ?? ''))];

        if (!empty($subscription['next_payment_at']) && ($nextPayment = strtotime($subscription['next_payment_at']))) {
            $params['end_date'] = date('Y-m-d H:i:s', $nextPayment);
        }

        db()->update('subscriptions')->params($params)->where('subscription_id', $id)->execute();

        return $subscription;
    }

    /**
     * @inheritDoc
     */
    public function webhook(): Event
    {
        $payload = (string) @file_get_contents('php://input');

        $headers = [
            'timestamp' => $_SERVER['HTTP_X_SEEV_TIMESTAMP'] ?? null,
            'signature' => $_SERVER['HTTP_X_SEEV_SIGNATURE'] ?? null,
            // signed with the endpoint's newest secret while one is being replaced
            'signature-current' => $_SERVER['HTTP_X_SEEV_SIGNATURE_CURRENT'] ?? null,
        ];

        if (!static::verifyWebhook($payload, $headers, $this->config['connection'] ?? [])) {
            return response()->exit('Invalid signature', 401);
        }

        // read the event from the bytes that were just verified
        $event = json_decode($payload, true);

        if (!is_array($event) || !isset($event['event'])) {
            return response()->exit('Invalid payload', 400);
        }

        return new Event(static::normalizeEvent($event, $_SERVER['HTTP_X_SEEV_EVENT_ID'] ?? null));
    }

    /**
     * @inheritDoc
     *
     * Arriving at the callback proves nothing, so the session is read from
     * Seev before it is returned.
     */
    public function callback(): ?Session
    {
        $reference = request()->get('ref')
            ?? request()->get('sessionRef')
            ?? request()->get('session_ref')
            ?? request()->get('reference');

        if (!is_string($reference) || trim($reference) === '') {
            return null;
        }

        return $this->session(trim($reference));
    }

    /**
     * @inheritDoc
     */
    public function tiers(?string $billingPeriod = null): array
    {
        if ($this->tiers === null) {
            $this->tiers = [];

            foreach (static::tierPrices($this->config['tiers'] ?? []) as $id => $tier) {
                $this->tiers[$id] = (new Tier($id, $tier))->toArray();
            }
        }

        if (!$billingPeriod) {
            return $this->tiers;
        }

        return array_filter($this->tiers, function ($tier) use ($billingPeriod) {
            return $tier['billingPeriod'] === $billingPeriod;
        });
    }

    /**
     * @inheritDoc
     */
    public function tier(string $id): ?array
    {
        return $this->tiers()[$id] ?? null;
    }

    /**
     * @inheritDoc
     */
    public function periods(): array
    {
        return array_values(array_unique(array_column($this->tiers(), 'billingPeriod')));
    }

    /**
     * @inheritDoc
     */
    public function providerName(): string
    {
        return 'seev';
    }

    /**
     * @inheritDoc
     */
    public function provider(): Provider
    {
        return $this->provider;
    }

    /**
     * @inheritDoc
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * Check that a webhook was sent by Seev.
     *
     * Seev signs "v1=" + hex(HMAC_SHA256(secret, timestamp + "." + body))
     * with the endpoint's signing secret. `secrets.webhook` may hold one
     * secret or a list, since sandbox and production endpoints each have
     * their own. A request with no usable header, an old timestamp, or a
     * connection with no secret set is never accepted.
     *
     * @param string $payload The raw request body, before any parsing
     * @param array $headers The `timestamp`, `signature` and `signature-current` header values
     * @param array $connection The seev connection from the billing config
     * @param int|null $now The current time, for tests
     */
    public static function verifyWebhook(string $payload, array $headers, array $connection, ?int $now = null): bool
    {
        $timestamp = $headers['timestamp'] ?? null;

        if (!is_string($timestamp) || !preg_match('/^[0-9]{1,12}$/', $timestamp)) {
            return false;
        }

        if (abs(($now ?? time()) - (int) $timestamp) > static::WEBHOOK_TOLERANCE) {
            return false;
        }

        $secrets = array_filter((array) ($connection['secrets.webhook'] ?? []), function ($secret) {
            return is_string($secret) && $secret !== '';
        });

        foreach ($secrets as $secret) {
            $expected = 'v1=' . hash_hmac('sha256', $timestamp . '.' . $payload, $secret);

            foreach (['signature-current', 'signature'] as $header) {
                $signature = $headers[$header] ?? null;

                if (is_string($signature) && $signature !== '' && hash_equals($expected, trim($signature))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Turn a Seev webhook body into the shape Leaf Billing's Event reads.
     *
     * Payment events carry a `transaction` and subscription events a
     * `subscription`. Either one becomes `data.object`, so the Event
     * helpers (user, subscription, metadata, ...) work as they do for
     * other providers.
     *
     * @param array $payload The decoded webhook body
     * @param string|null $eventId The X-Seev-Event-ID header
     */
    public static function normalizeEvent(array $payload, ?string $eventId = null): array
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        if (is_array($data['subscription'] ?? null)) {
            $object = $data['subscription'];
            $metadata = is_array($object['metadata'] ?? null) ? $object['metadata'] : [];

            $object['cycle'] = $data['cycle'] ?? null;
            $object['pay_url'] = $data['pay_url'] ?? null;
        } else {
            $object = is_array($data['transaction'] ?? null) ? $data['transaction'] : [];

            // what you sent as `meta` comes back under `developer`
            $metadata = is_array($object['metadata']['developer'] ?? null) ? $object['metadata']['developer'] : [];

            if (isset($object['amount'])) {
                // webhooks carry cedis while the API works in pesewas
                $object['amount_minor'] = (int) round(((float) $object['amount']) * 100);
            }
        }

        if (isset($metadata['leaf_user'])) {
            $metadata['user_id'] = $metadata['leaf_user'];
        }

        $object['metadata'] = $metadata;

        return [
            'type' => (string) $payload['event'],
            'data' => ['object' => $object],
            'id' => $payload['id'] ?? $eventId,
            'created' => isset($payload['createdAt']) ? (strtotime((string) $payload['createdAt']) ?: null) : null,
            'env' => $payload['env'] ?? null,
            // stable across redeliveries, unlike the event id
            'reference' => $object['reference'] ?? ($object['id'] ?? null),
        ];
    }

    /**
     * Was this session made by the given Seev business? Seev writes
     * `organizationId` and `seev_environment` into every session from the
     * key that created it, and a caller cannot set either one.
     *
     * @param Payment $payment The session, as read from Seev
     * @param string|null $organization Your Seev organization id
     * @param string|null $env sandbox or production, or null to accept both
     */
    public static function owns(Payment $payment, ?string $organization, ?string $env = null): bool
    {
        if (!$organization || !is_string($payment->metadata['organizationId'] ?? null)) {
            return false;
        }

        if (!hash_equals($organization, $payment->metadata['organizationId'])) {
            return false;
        }

        return !$env || $payment->env === $env;
    }

    /**
     * Expand config tiers into one entry per price, keyed by tier id
     *
     * @param array $tiers The `tiers` list from the billing config
     */
    public static function tierPrices(array $tiers): array
    {
        $prices = [];

        foreach ($tiers as $tier) {
            $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) ($tier['name'] ?? ''))), '-');

            if ($tier['price'] ?? null) {
                $prices[$slug] = array_merge($tier, [
                    'billingPeriod' => 'one-time',
                    'currency' => 'ghs',
                    'amount' => static::minorUnits($tier['price']),
                ]);

                continue;
            }

            foreach (array_keys(static::INTERVALS) as $period) {
                if (!($tier["price.$period"] ?? null)) {
                    continue;
                }

                $prices["$slug-$period"] = array_merge($tier, [
                    'type' => $period,
                    'billingPeriod' => $period,
                    'currency' => 'ghs',
                    'price' => $tier["price.$period"],
                    'amount' => static::minorUnits($tier["price.$period"]),
                ]);
            }
        }

        return $prices;
    }

    /**
     * Turn a price into pesewas.
     * 19.99 * 100 is 1998.9999... as a float, so the result is rounded.
     */
    public static function minorUnits($price): int
    {
        return (int) round(((float) $price) * 100);
    }

    /**
     * The payment reference at the end of a checkout link
     */
    public static function referenceFromUrl(string $url): ?string
    {
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        $reference = $path === '' ? '' : basename($path);

        return $reference === '' ? null : $reference;
    }

    /**
     * Map a Seev subscription status onto Leaf Billing's
     */
    public static function subscriptionStatus(string $status): string
    {
        switch ($status) {
            case 'active':
                return Subscription::STATUS_ACTIVE;
            case 'past_due':
                return Subscription::STATUS_PAST_DUE;
            case 'pending':
                return Subscription::STATUS_INCOMPLETE;
            default:
                // cancelled, completed and anything Seev adds later
                return Subscription::STATUS_CANCELLED;
        }
    }

    /**
     * Seev only sends a subscriber back to an https page. Anything else is
     * left out, and Seev shows its own receipt page instead.
     */
    protected static function secureUrl(?string $url): ?string
    {
        return ($url && stripos($url, 'https://') === 0 && strlen($url) <= 500) ? $url : null;
    }

    protected static function description(string $tierName): string
    {
        $appName = function_exists('_env') ? trim((string) _env('APP_NAME', '')) : '';

        return trim("$appName $tierName");
    }

    protected function findTier(array $data): ?array
    {
        if ($data['id'] ?? null) {
            return $this->tier($data['id']);
        }

        foreach ($this->tiers() as $tier) {
            if ($tier['name'] === ($data['name'] ?? null)) {
                return $tier;
            }
        }

        return null;
    }

    protected function currency(): string
    {
        return (string) ($this->config['connection']['currency']['name'] ?? 'GHS');
    }

    protected function callbackUrl(): string
    {
        return request()->getUrl() . ($this->config['urls']['success'] ?? '/billing/callback');
    }

    /**
     * The signed-in user as an array, when there is one
     */
    protected function user(): ?array
    {
        if (!function_exists('auth') || !($user = auth()->user())) {
            return null;
        }

        return [
            'id' => $user->id ?? null,
            'name' => $user->name ?? null,
            'email' => $user->email ?? null,
        ];
    }

    /**
     * The Seev business and environment this app takes payments for.
     * `SEEV_ORGANIZATION_ID` wins. Without it, both are learnt from the
     * first session this app creates and kept in storage.
     */
    protected function account(): array
    {
        $connection = $this->config['connection'] ?? [];
        $account = [
            'organization' => $connection['organization'] ?? null,
            'env' => $connection['env'] ?? null,
        ];

        if ($account['organization']) {
            return $account;
        }

        $path = StoragePath('billing/seev.json');

        if (!storage()->exists($path)) {
            return $account;
        }

        $saved = json_decode((string) storage()->read($path), true);

        // a saved business belongs to the key that was in use at the time
        if (!is_array($saved) || ($saved['key'] ?? null) !== $this->keyFingerprint()) {
            return $account;
        }

        return [
            'organization' => $saved['organization'] ?? null,
            'env' => $account['env'] ?? ($saved['env'] ?? null),
        ];
    }

    /**
     * Learn which business the key belongs to from a session it just made
     */
    protected function rememberAccount(string $reference): void
    {
        if ($this->account()['organization']) {
            return;
        }

        try {
            $payment = $this->provider->payments()->get($reference);
        } catch (\Throwable $th) {
            return;
        }

        if (!is_string($payment->metadata['organizationId'] ?? null)) {
            return;
        }

        storage()->createFile(StoragePath('billing/seev.json'), json_encode([
            'organization' => $payment->metadata['organizationId'],
            'env' => $payment->env,
            'key' => $this->keyFingerprint(),
        ]), ['recursive' => true]);
    }

    protected function keyFingerprint(): string
    {
        $connection = $this->config['connection'] ?? [];

        return hash('sha256', (string) ($connection['secrets.secretKey'] ?? $connection['secrets.apiKey'] ?? ''));
    }
}

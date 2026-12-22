<?php

namespace Leaf\Billing\Seev;

/**
 * Seev recurring payments
 * ----
 * /api/v1/developer/subscriptions. For verified businesses, in cedis.
 * These routes answer with the subscription itself, with no `data` wrapper.
 */
class Subscriptions
{
    protected Provider $provider;

    public function __construct(Provider $provider)
    {
        $this->provider = $provider;
    }

    /**
     * Start a subscription. The answer carries `checkout_url` for the first
     * payment and `pay_url`, the customer's own page for this subscription.
     *
     * @param array $params amount, currency, interval, interval_count, description, customer, total_cycles, redirect_url, metadata
     * @param string|null $idempotencyKey One stable key per sign-up, 128 characters at most
     */
    public function create(array $params, ?string $idempotencyKey = null): array
    {
        $headers = [];

        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        return $this->provider->request('POST', '/api/v1/developer/subscriptions', $params, $headers);
    }

    /**
     * Read a subscription with its cycles
     */
    public function get(string $id): array
    {
        return $this->provider->request('GET', '/api/v1/developer/subscriptions/' . rawurlencode($id));
    }

    /**
     * List subscriptions, newest first
     *
     * @param array $query status, page, limit
     */
    public function all(array $query = []): array
    {
        $queryString = http_build_query($query);

        return $this->provider->request(
            'GET',
            '/api/v1/developer/subscriptions' . ($queryString ? "?$queryString" : '')
        );
    }

    /**
     * Stop a subscription. No more payment requests are sent.
     *
     * @param string $id The subscription id
     * @param string|null $reason Up to 200 characters
     */
    public function cancel(string $id, ?string $reason = null): array
    {
        return $this->provider->request(
            'POST',
            '/api/v1/developer/subscriptions/' . rawurlencode($id) . '/cancel',
            $reason ? ['reason' => $reason] : null
        );
    }
}

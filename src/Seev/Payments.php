<?php

namespace Leaf\Billing\Seev;

/**
 * Seev checkout sessions
 * ----
 * POST /api/v1/developer/payments and GET /api/v1/developer/payments/{ref}
 */
class Payments
{
    protected Provider $provider;

    public function __construct(Provider $provider)
    {
        $this->provider = $provider;
    }

    /**
     * Create a checkout session
     *
     * @param array $params The Seev request body. Amounts are in pesewas.
     * @param string|null $idempotencyKey One stable key per order, 128 characters at most
     */
    public function create(array $params, ?string $idempotencyKey = null): Payment
    {
        $headers = [];

        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        $response = $this->provider->request('POST', '/api/v1/developer/payments', $params, $headers);

        return new Payment($response['data'] ?? []);
    }

    /**
     * Read a session by its reference. This is the answer to trust for
     * whether a payment went through. The route takes no key.
     */
    public function get(string $reference): Payment
    {
        $response = $this->provider->request(
            'GET',
            '/api/v1/developer/payments/' . rawurlencode($reference),
            null,
            [],
            false
        );

        return new Payment($response['data'] ?? []);
    }
}

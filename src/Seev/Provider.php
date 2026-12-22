<?php

namespace Leaf\Billing\Seev;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

/**
 * Seev API client
 * ----
 * Talks to the SeevPlus developer API. Sandbox and production share one
 * host: the secret key decides which one a request runs against.
 */
class Provider
{
    public const BASE_URL = 'https://api.seevplus.com';

    protected array $config;

    protected ClientInterface $client;

    protected string $secretKey;

    public function __construct(array $config = [])
    {
        $this->config = $config;
        $this->secretKey = trim((string) ($config['secrets.secretKey'] ?? $config['secrets.apiKey'] ?? ''));

        // a client can be passed in so tests never reach the network
        $this->client = ($config['client'] ?? null) instanceof ClientInterface
            ? $config['client']
            : new Client([
                'base_uri' => $config['provider.url'] ?? static::BASE_URL,
                'timeout' => 30,
            ]);
    }

    /**
     * Checkout sessions: one payment each
     */
    public function payments(): Payments
    {
        return new Payments($this);
    }

    /**
     * Recurring payments. Seev takes nothing automatically: every cycle
     * sends the customer a payment request they approve on their phone.
     */
    public function subscriptions(): Subscriptions
    {
        return new Subscriptions($this);
    }

    /**
     * Send a request and return the decoded body
     *
     * @param string $method GET or POST
     * @param string $path Path under the API host
     * @param array|null $body JSON body
     * @param array $headers Extra headers
     * @param bool $authenticate Send the secret key? The verify route takes none.
     * @throws Exception when Seev answers with anything other than 2xx
     */
    public function request(string $method, string $path, ?array $body = null, array $headers = [], bool $authenticate = true): array
    {
        $headers = array_merge(['Accept' => 'application/json'], $headers);

        if ($authenticate) {
            if ($this->secretKey === '') {
                throw new Exception('No Seev secret key is set. Add SEEV_SECRET_KEY to your environment.', 401);
            }

            $headers['Authorization'] = "Bearer {$this->secretKey}";
        }

        $options = [
            'headers' => $headers,
            'http_errors' => false,
        ];

        if ($body !== null) {
            $options['headers']['Content-Type'] = 'application/json';
            $options['body'] = json_encode($body);
        }

        $response = $this->client->request($method, $path, $options);
        $status = $response->getStatusCode();
        $payload = json_decode((string) $response->getBody(), true);

        if (!is_array($payload)) {
            $payload = [];
        }

        if ($status < 200 || $status >= 300) {
            // Seev sends the same text as `error` and `message`
            $message = $payload['message'] ?? $payload['error'] ?? 'Seev did not answer.';

            throw new Exception(is_string($message) ? $message : 'Seev did not answer.', $status);
        }

        return $payload;
    }
}

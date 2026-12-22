<?php

namespace Leaf\Billing\Seev;

/**
 * A Seev checkout session, shaped for Leaf Billing's Session class
 */
class Payment
{
    /** Statuses Seev documents as paid. Anything else is not paid. */
    public const PAID_STATUSES = ['completed', 'success'];

    /** Statuses that are final and not paid */
    public const FAILED_STATUSES = ['failed', 'declined', 'cancelled', 'canceled', 'expired'];

    /** The payment reference, PAY-... */
    public $id;

    /** Hosted checkout page. Empty for a USSD payment. */
    public $url;

    /** open, completed or expired, as Leaf Billing's Session reads it */
    public $status;

    /** paid or unpaid */
    public $payment_status;

    /** The status exactly as Seev sent it */
    public $seev_status;

    /** Amount asked for, in the currency's smallest unit */
    public $amount;

    /** Amount the session confirmed, in the currency's smallest unit */
    public $final_amount;

    public $currency;
    public $metadata;

    /** The Seev subscription this payment belongs to, when it has one */
    public $subscription;

    /** The payer's email. Seev has no customer records. */
    public $customer;

    /** sandbox or production */
    public $env;

    public $expires_at;
    public $payment_method_types;
    public $success_url;
    public $cancel_url;

    /** The session exactly as Seev sent it */
    public $data;

    public function __construct(array $session)
    {
        $status = strtolower((string) ($session['status'] ?? ''));
        $meta = is_array($session['meta'] ?? null) ? $session['meta'] : [];

        $this->id = (string) ($session['reference'] ?? '');
        $this->url = (string) ($session['checkout_url'] ?? '');
        $this->seev_status = $status;
        $this->payment_status = static::isPaidStatus($status) ? 'paid' : 'unpaid';
        $this->status = static::isPaidStatus($status)
            ? 'completed'
            : (static::isFailedStatus($status) ? 'expired' : 'open');
        $this->amount = isset($session['amount']) ? (int) $session['amount'] : null;
        $this->final_amount = isset($session['final_amount']) ? (int) $session['final_amount'] : $this->amount;
        $this->currency = isset($session['currency']) ? strtoupper((string) $session['currency']) : null;
        $this->metadata = $meta;
        $this->subscription = $meta['subscriptionId'] ?? null;
        $this->customer = (string) ($session['recipient']['email'] ?? '');
        $this->env = $session['env'] ?? ($meta['seev_environment'] ?? null);
        $this->expires_at = $session['expires_at'] ?? null;
        $this->payment_method_types = $session['channels'] ?? [];
        $this->success_url = $session['redirect_url'] ?? null;
        $this->cancel_url = $session['redirect_url'] ?? null;
        $this->data = $session;
    }

    public static function isPaidStatus(string $status): bool
    {
        return in_array(strtolower($status), static::PAID_STATUSES, true);
    }

    public static function isFailedStatus(string $status): bool
    {
        return in_array(strtolower($status), static::FAILED_STATUSES, true);
    }

    /**
     * Did the customer pay exactly what you asked for? Check this before
     * you fulfil an order: a paid status alone does not say how much.
     *
     * @param int $amount The amount you expected, in the smallest unit
     * @param string $currency The currency you expected
     */
    public function paid(int $amount, string $currency = 'GHS'): bool
    {
        return $this->payment_status === 'paid'
            && $this->final_amount === $amount
            && $this->currency === strtoupper($currency);
    }

    /**
     * Was this a sandbox session? A sandbox approval is a button press
     * and never moved money.
     */
    public function isSandbox(): bool
    {
        return $this->env === 'sandbox';
    }

    public function toArray(): array
    {
        return $this->data;
    }
}

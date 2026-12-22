# Leaf Billing: Seev

Take payments in Ghana from a Leaf app with [Seev](https://seevplus.com). Your customers pay by mobile money, USSD or USDC, and you handle it with the same `billing()` calls you use for Stripe and Paystack.

```bash
leaf install seev
```

Or with Composer:

```bash
composer require leafs/seev
```

## Setup

Create a Checkout API key in your SeevPlus dashboard under **Seev API**, then add it to your `.env`:

```env
BILLING_PROVIDER=seev
SEEV_SECRET_KEY=your-secret-key
SEEV_WEBHOOK_SECRET=your-webhook-signing-secret
SEEV_ORGANIZATION_ID=your-organization-id
```

Add the connection to `config/billing.php`:

```php
'connections' => [
    'seev' => [
        'driver' => 'seev',
        'secrets.secretKey' => _env('SEEV_SECRET_KEY'),
        'secrets.webhook' => _env('SEEV_WEBHOOK_SECRET'),
        'organization' => _env('SEEV_ORGANIZATION_ID'),
        'currency' => [
            'name' => 'ghs',
            'symbol' => 'GH₵',
            'locale' => 'en_GH',
        ],
    ],
],
```

Sandbox and production use the same host. The key you set decides which one a payment runs against, so a sandbox key never moves money.

## Take a payment

Amounts are in pesewas, so `10000` is GH₵100.00.

```php
$session = billing()->charge([
    'amount' => 10000,
    'name' => 'Ama Mensah',
    'email' => 'ama.mensah@gmail.com',
    'metadata' => ['order' => 'order_123'],
    'idempotencyKey' => 'order_123',
]);

return response()->redirect($session->url());
```

Leave out `name` and `email` to use the signed-in user. Seev asks for the details your customer really gave you, so never send placeholders.

Use one `idempotencyKey` per order. A retry with the same key gets the first checkout back and the customer is never charged twice.

## Confirm it

Seev sends the customer back to `/billing/callback` when they finish. Arriving there proves nothing, so read the session before you hand anything over:

```php
$session = billing()->callback();

if (!$session) {
    // unknown, or not a payment made for your business
    return response()->redirect('/orders/pending');
}

$payment = $session->session();

if ($payment->paid(10000)) {
    // paid in full, in cedis
}
```

`paid()` checks the status, the amount and the currency together. A paid status alone does not tell you how much was paid.

### Why the organization id matters

Seev's lookup route takes no key, which means anyone can read any session by its reference. Without a check, a stranger could pay their own Seev business and show your callback that reference.

`billing()->session()` and `billing()->callback()` only return a session when Seev's own record says your business created it, in the same environment as your key. Set `SEEV_ORGANIZATION_ID` so the check works from the first request. If you leave it out, the driver learns it from the first payment this app creates and keeps it in `storage/billing/seev.json`.

## Webhooks

Open **Seev API** in your dashboard, go to **Webhooks**, and create an endpoint that points at `/billing/webhook`, and put its signing secret in `SEEV_WEBHOOK_SECRET`. Sandbox and production endpoints each have their own secret. To accept both in one app, pass a list:

```php
'secrets.webhook' => [_env('SEEV_WEBHOOK_SECRET'), _env('SEEV_SANDBOX_WEBHOOK_SECRET')],
```

```php
$event = billing()->webhook();

if ($event->is('payment.succeeded')) {
    $transaction = $event->data()['object'];
    $reference = $transaction['reference'];
    $pesewas = $transaction['amount_minor'];

    // mark the order paid, once per reference
}
```

`billing()->webhook()` refuses a request with a wrong signature or a timestamp more than five minutes off. Three things to keep in mind when you write the handler:

- Seev tries each delivery once, with an 8 second limit. Answer quickly and do slow work afterwards.
- The same event can arrive more than once, and a replay from the dashboard has a new event id. Key your handler on the reference.
- Webhook amounts are in cedis. `amount_minor` is the same amount in pesewas, to match what you sent.

| Event | When |
| --- | --- |
| `payment.succeeded` | A checkout payment completed |
| `payment.failed` | A checkout payment failed or was cancelled |
| `subscription.activated` | The first payment of a subscription landed |
| `subscription.payment_due` | A new cycle was issued and the customer was sent a request |
| `subscription.past_due` | A cycle went unpaid past its grace period |
| `subscription.cancelled` | Stopped by you, the customer, or three unpaid cycles |
| `subscription.completed` | The last cycle of a fixed-length subscription was paid |

## Subscriptions

Seev's recurring payments are for verified businesses and run in cedis. Nothing is taken automatically. The customer pays the first cycle at checkout. For each later cycle Seev sends them an email and SMS with a link, and they approve the payment on their phone.

Define tiers in `config/billing.php` as usual. Each period price becomes a tier with an id like `starter-monthly`.

```php
$session = billing()->subscribe(['id' => 'starter-monthly']);

return response()->redirect($session->url());
```

Then in your webhook handler:

```php
if ($event->is('subscription.activated')) {
    $event->activateSubscription();
}

if ($event->is('subscription.past_due')) {
    $event->markSubscriptionPastDue();
}

if ($event->is('subscription.cancelled') || $event->is('subscription.completed')) {
    $event->cancelSubscription();
}
```

Seev sends no event when a later cycle is paid. When you need the current state, for example when a past due customer comes back, ask Seev:

```php
billing()->refresh($subscriptionId);
```

That updates the subscription's row with Seev's status and next payment date.

### What Seev does differently

| Call | On Seev |
| --- | --- |
| `cancelSubscription()` | Stops future payment requests. The customer keeps what they paid for. |
| `changeSubscription()` | Returns `false`. Cancel, then subscribe to the new tier. |
| `resumeSubscription()` | Returns `false`. Subscribe again. |
| `portal()` | Returns `null`. Customers pay or stop from the link in each request. |
| Trials | Not supported. The first payment happens at checkout. |

The subscriber's return page must be `https`. On a local `http` address the driver leaves it out and Seev shows its own receipt page.

## Not available yet

- Refunds. Make them from your SeevPlus dashboard.
- Card payments at checkout.

## Using the API directly

```php
$seev = billing()->provider();

$payment = $seev->payments()->get('PAY-20260718-abc');
$subscriptions = $seev->subscriptions()->all(['status' => 'active']);
```

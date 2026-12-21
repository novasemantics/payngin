# Payngin

Small, stateless payment SDK for Nepali gateways. Laravel 12–13, PHP 8.3+.

Payngin is Stripe-like: create a payment, verify the provider callback in **your own** route, look up a status later, and refund where the provider supports it. The package keeps no state — no database, no models, no migrations, no routes, no events. Your application owns orders, persistence, routes, and status handling.

## Requirements

- PHP 8.3+
- Laravel 12 or 13

## Install

```bash
composer require novasemantics/payngin
php artisan vendor:publish --tag=payngin-config
```

The service provider and `Payngin` facade are auto-discovered.

## Configure

Set the driver credentials in `.env`. Only the driver you use needs credentials; other drivers stay unconfigured and are skipped by `Payngin::available()`.

```dotenv
PAYNGIN_HTTP_TIMEOUT=15
PAYNGIN_HTTP_CONNECT_TIMEOUT=5

# eSewa
ESEWA_ENVIRONMENT=sandbox
ESEWA_PRODUCT_CODE=EPAYTEST
ESEWA_SECRET_KEY=
# ESEWA_FORM_URL=
# ESEWA_STATUS_URL=

# Khalti
KHALTI_ENVIRONMENT=sandbox
KHALTI_SECRET_KEY=
PAYNGIN_WEBSITE_URL=https://your-app.test
# KHALTI_BASE_URL=

# Fonepay
FONEPAY_ENVIRONMENT=sandbox
FONEPAY_MERCHANT_CODE=
FONEPAY_SECRET_KEY=
FONEPAY_USERNAME=
FONEPAY_PASSWORD=
# FONEPAY_CLIENT_API_BASE_URL=
# FONEPAY_MERCHANT_API_BASE_URL=
FONEPAY_VERIFICATION_MODE=auto

# ConnectIPS
CONNECTIPS_ENVIRONMENT=sandbox
CONNECTIPS_BASE_URL=https://uat.connectips.com
CONNECTIPS_MERCHANT_ID=
CONNECTIPS_APP_ID=
CONNECTIPS_APP_NAME=
CONNECTIPS_PASSWORD=
CONNECTIPS_PFX_PATH=
CONNECTIPS_PFX_PASSWORD=
# CONNECTIPS_PRIVATE_KEY_PATH=
```

Amounts are integer minor units (paisa) wrapped in an immutable `Money` object. There is no global currency setting: every `PaymentRequest` carries NPR.

## Quickstart

### 1. Create a payment

```php
use Novasemantics\Payngin\Data\PaymentRequest;
use Novasemantics\Payngin\Facades\Payngin;
use Novasemantics\Payngin\Money\Currency;
use Novasemantics\Payngin\Support\AmountParser;

$initiation = Payngin::driver('esewa')->createPayment(
    PaymentRequest::make(AmountParser::toMoney('1500.00', Currency::NPR), 'ORDER-1001')
        ->description('Order 1001')
        ->customer('Sita', 'sita@example.com', '9800000000')
        ->returnUrl(route('payments.callback', ['gateway' => 'esewa']))
);

return $initiation->toResponse($request);
```

`toResponse()` returns a redirect for redirect gateways, an auto-submit form for form-post gateways (eSewa, ConnectIPS), or JSON when the request expects JSON. Persist your reference (and `$initiation->gatewayReference` when present, e.g. Khalti's `pidx`) before sending the customer to the gateway.

Reference rules differ per provider: eSewa accepts `A-Z`, `a-z`, `0-9`, and `-`; Fonepay needs 3–25 characters; ConnectIPS needs 20 or fewer. A single per-attempt reference such as `ORDER-1001-A1B2` works for all three.

### 2. Verify in your callback route

Register the route yourself and pass the provider's return request to `verify()`:

```php
use Illuminate\Http\Request;
use Novasemantics\Payngin\Facades\Payngin;

Route::get('/payments/callback/{gateway}', function (Request $request, string $gateway) {
    $result = Payngin::driver($gateway)->verify($request);

    $payment = Payment::where('reference', $result->reference)->firstOrFail();

    $payment->update([
        'status' => $result->status,              // PaymentStatus enum
        'transaction_id' => $result->transactionId,
        'gateway_status' => $result->gatewayStatus,
        'response_payload' => $result->raw,
    ]);

    return redirect()->route('orders.show', $payment->order);
})->name('payments.callback');
```

`verify()` always confirms with the provider server-side (and verifies signatures where the provider signs callbacks). A redirect alone is never proof of payment.

Provider-specific requirements:

- **ConnectIPS** returns only `?TXNID=` to its registered static URL. Pass the amount: `verify($request, $payment->money())`.
- **eSewa** failure returns carry no `data` parameter, so `verify()` throws `InvalidCallbackException`. Fall back to `lookup($reference, $amount)`.
- **Khalti** ignores the optional amount; it confirms by `pidx`. Store the `pidx` (`$initiation->gatewayReference`) and require the callback's `pidx` to match it before applying the result — `lookup` proves the payment happened, not which order it belongs to, and the callback's `purchase_order_id` is not authenticated. Also compare `$result->amount` with your payment amount.
- **Fonepay** verifies the signed response `DV` and then performs server verification. It uses the callback `R_AMT`, or the amount you pass.

Catch `InvalidCallbackException` / `InvalidSignatureException` for rejected callbacks and `VerificationTransportException` when the provider cannot be reached. A transport failure is not a failed payment: keep it pending and retry with `lookup()`.

### 3. Look up a status

```php
$result = Payngin::driver('khalti')->lookup($payment->lookup_reference, $payment->money());
```

Use `$initiation->lookupReference()` (or store it) as the lookup id. It is the gateway reference when one exists (Khalti `pidx`), otherwise your reference. Khalti ignores the amount; eSewa, Fonepay (txnVerification mode), and ConnectIPS require it.

### 4. Refund (Khalti only)

```php
use Novasemantics\Payngin\Contracts\SupportsRefunds;
use Novasemantics\Payngin\Data\RefundRequest;
use Novasemantics\Payngin\Money\Money;

$driver = Payngin::driver('khalti');

if ($driver instanceof SupportsRefunds) {
    $refund = $driver->refund(
        $payment->transaction_id,
        RefundRequest::make(Money::npr(50000))->reason('Customer request')
    );

    $refund->isCompleted(); // bool
}
```

Khalti supports full and partial refunds. The refund amount is in paisa. `RefundRequest::mobile()` requests a bank refund to that wallet number instead of a wallet refund. eSewa, Fonepay, and ConnectIPS refunds must be handled manually in the provider dashboard.

### 5. Capabilities

```php
use Novasemantics\Payngin\Support\Capability;

$capabilities = Payngin::capabilities('khalti');

$capabilities->refunds;         // true
$capabilities->partialRefunds;  // true
$capabilities->statusLookup;    // true
$capabilities->supports(Capability::REFUNDS); // true

Payngin::available(); // ['khalti' => Capabilities, ...] for configured drivers only
```

There is no default driver or `PAYNGIN_DRIVER` setting. Always name the gateway: `Payngin::driver('khalti')` or a fluent accessor such as `Payngin::esewa()`, `Payngin::khalti()`, `Payngin::fonepay()`, and `Payngin::connectips()`. `Payngin::capabilities('khalti')` also requires a gateway name.

## How it works

1. `createPayment(PaymentRequest)` builds the provider payload and returns an `Initiation` (redirect URL or form-post fields). Nothing is stored.
2. The customer pays at the provider and returns to your callback route. `verify($request, ?Money $amount)` parses the callback, verifies signatures, confirms with the provider, and returns a `PaymentResult`.
3. `lookup($id, ?Money $amount)` queries the provider later and returns the same `PaymentResult`.
4. `refund($transactionId, RefundRequest)` is available on drivers that implement `SupportsRefunds`.

Statuses are a `PaymentStatus` enum: `Pending`, `Paid`, `Failed`, `Canceled`, `Expired`, `Ambiguous`, `PartiallyRefunded`, `Refunded`, with `isPaid()`, `isPending()`, `isFailure()`, and `isRefunded()` helpers. Unknown or unavailable provider responses map to `Ambiguous`, never to `Paid`.

## Supported gateways

| Gateway | Driver | Initiation | Verify needs | Lookup needs | Refunds |
|---|---|---|---|---|---|
| eSewa ePay v2 | `esewa` | Signed form POST | `data` query param, or lookup on failure | Your reference + amount | No |
| Khalti KPG-2 | `khalti` | Redirect | `pidx` query param | `pidx` | Full/partial |
| Fonepay Web | `fonepay` | Signed GET redirect | Signed response `DV` + server verification | PRN + amount, txnVerification credentials | No |
| ConnectIPS | `connectips` | RSA-signed form POST | `TXNID` + amount | TXNID + amount | No |

## Limitations

- **No webhooks.** None of the supported providers publish documented webhooks for these products, and the package has none.
- **No QR.** The former Fonepay dynamic QR support is removed. Nothing QR-related remains in the package.
- **No payment links.** Not provided by these integrations.
- **Refunds are Khalti-only.** Full and partial refunds through `SupportsRefunds`; other gateways are manual.
- **No persistence, events, routes, controllers, or commands.** You own orders, payments, callbacks, status handling, retries, and responses.
- **No automatic status handling or reconciliation.** Call `lookup()` when you need to refresh a pending payment.
- **NPR only.**
- **eSewa sandbox caveat (2026-12-21):** `rc-epay.esewa.com.np` / `rc.esewa.com.np` (163.61.249.119) still time out from this network, and the production form host rejects `EPAYTEST` (`Unable to fetch merchant key`). The production status API accepts `EPAYTEST`; use live credentials or override `ESEWA_FORM_URL` / `ESEWA_STATUS_URL`.
- **Khalti refund lookup caveat:** a full refund is reflected by lookup as `status: Completed, refunded: true` (mapped to `Refunded`); partial refunds are not exposed by pidx lookup — rely on the `refund()` result/consumer state.

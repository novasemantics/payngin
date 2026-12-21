<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="art/logo-on-dark.svg">
    <img src="art/logo-on-light.svg" alt="Payngin" width="264">
  </picture>
</p>

<p align="center">
  <a href="https://packagist.org/packages/novasemantics/payngin"><img src="https://img.shields.io/packagist/v/novasemantics/payngin?style=for-the-badge&amp;label=packagist&amp;color=4F46E5&amp;logo=packagist&amp;logoColor=white" alt="Packagist version"></a>
  <a href="https://packagist.org/packages/novasemantics/payngin"><img src="https://img.shields.io/packagist/dt/novasemantics/payngin?style=for-the-badge&amp;label=downloads&amp;color=4F46E5&amp;logo=packagist&amp;logoColor=white" alt="Packagist downloads"></a>
  <a href="https://github.com/novasemantics/payngin/actions/workflows/tests.yml"><img src="https://img.shields.io/github/actions/workflow/status/novasemantics/payngin/tests.yml?branch=main&amp;style=for-the-badge&amp;label=tests&amp;logo=github&amp;logoColor=white" alt="Tests passing"></a>
  <a href="https://www.php.net/"><img src="https://img.shields.io/badge/php-8.3%2B-777BB4?style=for-the-badge&amp;logo=php&amp;logoColor=white" alt="PHP 8.3+"></a>
  <a href="https://laravel.com/"><img src="https://img.shields.io/badge/laravel-12%20%7C%2013-FF2D20?style=for-the-badge&amp;logo=laravel&amp;logoColor=white" alt="Laravel 12 or 13"></a>
  <a href="LICENSE"><img src="https://img.shields.io/github/license/novasemantics/payngin?style=for-the-badge&amp;color=4F46E5&amp;label=license" alt="MIT license"></a>
</p>

# Payngin

A Laravel payment gateway SDK for eSewa ePay v2, Khalti KPG-2, Fonepay Web and ConnectIPS.

Payngin handles provider request signing, callback verification, status lookup and Khalti refunds. It does not store payment records or manage your application state, routes or order statuses; those remain in your application.

Published on Packagist: [novasemantics/payngin](https://packagist.org/packages/novasemantics/payngin).

## Installation

```bash
composer require novasemantics/payngin
```

Optionally publish the package config:

```bash
php artisan vendor:publish --tag=payngin-config
```

The service provider and `Payngin` facade are discovered automatically.

## Requirements

- PHP 8.3+
- Laravel 12 or 13
- All amounts are integer paisa, represented by `Money` (NPR only)

## Configuration

Credentials are read from `config/payngin.php`, which reads the following environment variables:

| Gateway | Driver key | Required | Optional |
|---|---|---|---|
| eSewa ePay v2 | `esewa` | `ESEWA_PRODUCT_CODE`, `ESEWA_SECRET_KEY` | `ESEWA_ENVIRONMENT` (`sandbox` default), `ESEWA_FORM_URL`, `ESEWA_STATUS_URL` |
| Khalti KPG-2 | `khalti` | `KHALTI_SECRET_KEY`, `PAYNGIN_WEBSITE_URL` (or `APP_URL`) | `KHALTI_ENVIRONMENT` (`sandbox` default), `KHALTI_BASE_URL`; config `min_amount_paisa` (default `1000`) |
| Fonepay Web | `fonepay` | `FONEPAY_MERCHANT_CODE`, `FONEPAY_SECRET_KEY` | `FONEPAY_ENVIRONMENT` (`sandbox` default), `FONEPAY_USERNAME`, `FONEPAY_PASSWORD`, `FONEPAY_VERIFICATION_MODE` (`auto` default), `FONEPAY_CLIENT_API_BASE_URL`, `FONEPAY_MERCHANT_API_BASE_URL` |
| ConnectIPS | `connectips` | `CONNECTIPS_MERCHANT_ID`, `CONNECTIPS_APP_ID`, `CONNECTIPS_APP_NAME`, `CONNECTIPS_PASSWORD`, and either `CONNECTIPS_PFX_PATH` + `CONNECTIPS_PFX_PASSWORD` or `CONNECTIPS_PRIVATE_KEY_PATH` | `CONNECTIPS_ENVIRONMENT` (`sandbox` default), `CONNECTIPS_BASE_URL` (sandbox default `https://uat.connectips.com`; required for `live`, use `https://login.connectips.com`) |

Environment values:

| Configuration key | Accepted values | Default | Effect |
|---|---|---|---|
| `ESEWA_ENVIRONMENT` | `sandbox`, `live` | `sandbox` | Selects eSewa endpoints: `sandbox` → form `https://rc-epay.esewa.com.np/api/epay/main/v2/form`, status `https://rc.esewa.com.np/api/epay/transaction/status/`; `live` → form `https://epay.esewa.com.np/api/epay/main/v2/form`, status `https://epay.esewa.com.np/api/epay/transaction/status/` |
| `KHALTI_ENVIRONMENT` | `sandbox`, `live` | `sandbox` | Selects Khalti API and refund host: `sandbox` → API `https://dev.khalti.com/api/v2`, payment page `https://test-pay.khalti.com/?pidx=...`, refund `https://dev.khalti.com/api/merchant-transaction/{id}/refund/`; `live` → API `https://khalti.com/api/v2`, payment page `https://pay.khalti.com/?pidx=...`, refund `https://khalti.com/api/merchant-transaction/{id}/refund/` |
| `FONEPAY_ENVIRONMENT` | `sandbox`, `live` | `sandbox` | Selects Fonepay hosts: `sandbox` → client API `https://dev-clientapi.fonepay.com`, merchant API `https://dev-merchantapi.fonepay.com`; `live` → client API `https://clientapi.fonepay.com`, merchant API `https://merchantapi.fonepay.com` |
| `FONEPAY_VERIFICATION_MODE` | `auto`, `txn_verification`, `legacy` | `auto` | `auto` uses txnVerification when `FONEPAY_USERNAME` and `FONEPAY_PASSWORD` are both set, otherwise legacy; `txn_verification` always uses the JSON txnVerification API and requires those credentials; `legacy` always uses the XML verification API and cannot use `lookup()` |
| `CONNECTIPS_ENVIRONMENT` | `sandbox`, `live` | `sandbox` | Validates the environment; `live` requires an explicit `CONNECTIPS_BASE_URL` |
| `CONNECTIPS_BASE_URL` | URL | sandbox: `https://uat.connectips.com` | Base host for ConnectIPS login and validation. Set `https://login.connectips.com` for live |

An unsupported environment or verification mode value causes the driver to throw `DriverNotConfiguredException` with the config key path.

**Endpoint overrides:** `ESEWA_FORM_URL` and `ESEWA_STATUS_URL` replace the eSewa form/status URLs regardless of environment. `KHALTI_BASE_URL` replaces the Khalti API base (the refund root is derived from its scheme/host/port; an optional `refund_base_url` config key overrides the refund root directly). `FONEPAY_CLIENT_API_BASE_URL` and `FONEPAY_MERCHANT_API_BASE_URL` replace the Fonepay client/merchant API hosts. `CONNECTIPS_BASE_URL` replaces the ConnectIPS base URL.

Environment examples:

```dotenv
# Sandbox (defaults)
ESEWA_ENVIRONMENT=sandbox
KHALTI_ENVIRONMENT=sandbox
FONEPAY_ENVIRONMENT=sandbox
CONNECTIPS_ENVIRONMENT=sandbox

# Live
ESEWA_ENVIRONMENT=live
KHALTI_ENVIRONMENT=live
FONEPAY_ENVIRONMENT=live
FONEPAY_VERIFICATION_MODE=txn_verification
CONNECTIPS_ENVIRONMENT=live
CONNECTIPS_BASE_URL=https://login.connectips.com
```

Use test credentials from each provider's sandbox dashboard with `sandbox`, and production credentials with `live`. Do not mix a sandbox key with `live` (or vice versa). If you cache configuration with `php artisan config:cache`, run `php artisan config:clear` after changing environment variables.

Shared HTTP client timeouts (`PAYNGIN_HTTP_TIMEOUT` default `15` seconds, `PAYNGIN_HTTP_CONNECT_TIMEOUT` default `5` seconds):

```dotenv
PAYNGIN_HTTP_TIMEOUT=15
PAYNGIN_HTTP_CONNECT_TIMEOUT=5
```

There is no default driver. Every call must name a driver:

```php
use Novasemantics\Payngin\Facades\Payngin;

$driver = Payngin::driver('khalti');
$driver = Payngin::khalti(); // fluent shortcut for the same instance
```

A driver validates its own configuration when first resolved. To see which drivers are configured:

```php
$available = Payngin::available(); // ['esewa' => Capabilities, 'khalti' => Capabilities, ...]
```

Configured drivers are cached per request. Use `Payngin::forgetDrivers()` if you change configuration at runtime.

## Core objects

All data objects are immutable (`readonly`) classes under `Novasemantics\Payngin\Data` and `Novasemantics\Payngin\Money`.

### Money

Amounts are always integer minor units (paisa). Never pass a float or a rupee decimal to a driver.

```php
use Novasemantics\Payngin\Money\Currency;
use Novasemantics\Payngin\Money\Money;
use Novasemantics\Payngin\Support\AmountParser;

$amount = Money::npr(150000);              // NPR 1,500.00 in paisa
$amount = Money::of(150000, Currency::NPR);
$amount = AmountParser::toMoney('1500.00', Currency::NPR);

$amount->amount();                         // 150000
$amount->format();                         // "NPR 1,500.00"
$amount->toDecimalString();                // "1500.00"
$amount->plus(Money::npr(5000));           // Money::npr(155000)
$amount->multiply(2);                      // Money::npr(300000)
$amount->isPositive();                     // true
$amount->equals(Money::npr(150000));       // true
```

`Money` also provides `minus()`, `isZero()`, `isGreaterThan()`, `isGreaterThanOrEqualTo()`, `isLessThan()` and `isLessThanOrEqualTo()`.

### PaymentRequest

`PaymentRequest` describes one payment attempt. Pass it to a driver's `createPayment()` method.

```php
use Novasemantics\Payngin\Data\PaymentRequest;
use Novasemantics\Payngin\Money\Money;

$request = PaymentRequest::make(Money::npr(150000), 'ORDER-1001-A1')
    ->description('Order 1001')
    ->customer('Sita Sharma', 'sita@example.com', '9800000000')
    ->returnUrl(route('payments.callback', ['gateway' => 'khalti']))
    ->option('amount_breakdown', [
        ['label' => 'Momos', 'amount' => 140000],
        ['label' => 'Delivery', 'amount' => 10000],
    ]);
```

Properties:

| Property | Type | Description |
|---|---|---|
| `amount` | `Money` | Positive amount in paisa |
| `reference` | `string` | Your unique per-attempt reference (sent to the provider) |
| `description` | `?string` | Product or order description |
| `customer` | `?Customer` | Optional customer details |
| `successUrl` | `?string` | Return URL after a successful payment |
| `failureUrl` | `?string` | Return URL after a failure or cancellation |
| `options` | `array<string, mixed>` | Driver-specific options (see each provider below) |

Builder methods:

| Method | Description |
|---|---|
| `PaymentRequest::make(Money $amount, string $reference)` | Create a request |
| `description(string $description)` | Set the description |
| `customer(?string $name = null, ?string $email = null, ?string $phone = null)` | Set customer details |
| `withCustomer(Customer $customer)` | Set a `Customer` object directly |
| `returnUrl(string $url)` | Set both `successUrl` and `failureUrl` |
| `successUrl(string $url)` / `failureUrl(string $url)` | Set either URL individually |
| `option(string $key, mixed $value)` / `options(array $options)` | Add driver-specific options |

The constructor validates that the amount is positive, the reference is not empty and any URL is a valid HTTP(S) URL. Invalid input throws `InvalidPaymentRequestException`.

`Customer` is a small readonly object with nullable `name`, `email` and `phone`; `Customer::make(...)` creates it and `toArray()` omits null fields.

### Initiation

`createPayment()` returns an `Initiation` object describing what to do with the customer next.

```php
$initiation = Payngin::driver('khalti')->createPayment($request);
```

Properties:

| Property | Type | Description |
|---|---|---|
| `type` | `InitiationType` | `InitiationType::Redirect` or `InitiationType::FormPost` |
| `reference` | `string` | The `reference` from your `PaymentRequest` |
| `gatewayReference` | `?string` | Provider identifier when the provider returns one (Khalti `pidx`); `null` otherwise |
| `url` | `?string` | Redirect target URL or form action URL |
| `fields` | `array<string, string>` | Form fields for `FormPost` initiations; empty for redirects |

Methods:

| Method | Description |
|---|---|
| `lookupReference()` | Returns `gatewayReference ?? reference`; use this as the id for `lookup()` |
| `toArray()` / `jsonSerialize()` | Array with `type`, `reference`, optional `gateway_reference`, `url` and optional `fields` |
| `toResponse($request)` | Returns a response for your controller |

What each driver returns:

| Driver | `type` | `url` | `fields` | `gatewayReference` |
|---|---|---|---|---|
| eSewa | `form_post` | eSewa form endpoint | Signed eSewa form fields | `null` |
| Khalti | `redirect` | Khalti `payment_url` | `[]` | Khalti `pidx` |
| Fonepay | `redirect` | Signed Fonepay URL | `[]` | `null` |
| ConnectIPS | `form_post` | ConnectIPS login endpoint | Signed ConnectIPS form fields | `null` |

Use `toResponse($request)` from a controller for the standard browser flow:

```php
return $initiation->toResponse($request);
```

It returns:

- a JSON response of `toArray()` when `$request->expectsJson()`,
- otherwise a redirect response for `redirect` initiations,
- otherwise an auto-submitting HTML form for `form_post` initiations.

Persist `reference` and, when present, `gatewayReference` before returning the response:

```php
$payment = Payment::create([
    'gateway' => 'khalti',
    'reference' => $initiation->reference,
    'gateway_reference' => $initiation->gatewayReference,
    'amount' => $order->total,
    'status' => 'pending',
]);

return $initiation->toResponse($request);
```

You can also inspect the initiation directly, for example to render your own form:

```php
if ($initiation->type === InitiationType::FormPost) {
    // $initiation->url and $initiation->fields
}
```

### PaymentResult

`verify()` and `lookup()` both return a `PaymentResult`.

| Property | Type | Description |
|---|---|---|
| `status` | `PaymentStatus` | Normalized payment status |
| `amount` | `?Money` | Provider-reported amount when available; may be `null` if the provider response does not include a valid amount |
| `reference` | `?string` | Your reference from the callback/lookup when the driver can associate it |
| `transactionId` | `?string` | Provider transaction identifier (used for refunds on Khalti) |
| `gatewayStatus` | `?string` | Provider's raw status text |
| `raw` | `array` | Raw provider response payload for storage/debugging |
| `failureReason` | `?string` | Normalized reason such as `not_found`, `expired`, `canceled`, `ambiguous_status`, `pidx_mismatch`, `reference_mismatch` or `service_unavailable` |

`$result->isPaid()` is shorthand for `$result->status->isPaid()`.

### RefundRequest and RefundResult

`RefundRequest` is passed to `refund()` on drivers implementing `SupportsRefunds`.

```php
use Novasemantics\Payngin\Data\RefundRequest;
use Novasemantics\Payngin\Money\Money;

$refundRequest = RefundRequest::make(Money::npr(50000))
    ->reason('Customer request')
    ->mobile('9800000000'); // optional: request a bank refund instead of wallet refund
```

| Property/Method | Description |
|---|---|
| `amount` | Positive `Money` amount in paisa |
| `reason` | Optional note for your own records |
| `mobile` | Optional wallet number for a bank refund (Khalti) |
| `RefundRequest::make(Money $amount)` | Create a request |
| `reason(string $reason)` | Set the reason |
| `mobile(string $mobile)` | Set the mobile number |

`RefundResult`:

| Property | Type | Description |
|---|---|---|
| `status` | `RefundStatus` | `RefundStatus::Completed` or `RefundStatus::Failed` |
| `amount` | `?Money` | Requested refund amount |
| `transactionId` | `?string` | Provider transaction identifier |
| `gatewayStatus` | `?string` | Provider response detail |
| `raw` | `array` | Raw provider response |
| `failureReason` | `?string` | Provider error detail or fallback reason |

`$result->isCompleted()` returns `true` only when the refund succeeded.

### Capabilities

Every driver exposes a `Capabilities` object:

```php
$capabilities = Payngin::capabilities('khalti');

$capabilities->refunds;          // bool
$capabilities->partialRefunds;   // bool
$capabilities->statusLookup;     // bool
$capabilities->toArray();        // ['refunds' => ..., 'partial_refunds' => ..., 'status_lookup' => ...]
$capabilities->supports(Capability::REFUNDS);
```

`Payngin::available()` returns the same objects only for configured drivers.

### Status enums

`PaymentStatus` cases:

| Case | Value | Helpers |
|---|---|---|
| `Pending` | `pending` | `isPending(): true` |
| `Paid` | `paid` | `isPaid(): true` |
| `Failed` | `failed` | `isFailure(): true` |
| `Canceled` | `canceled` | `isFailure(): true` |
| `Expired` | `expired` | `isFailure(): true` |
| `Ambiguous` | `ambiguous` | `isPending(): true`; requires review |
| `PartiallyRefunded` | `partially_refunded` | `isRefunded(): true` |
| `Refunded` | `refunded` | `isRefunded(): true` |

Unknown or incomplete provider responses map to `Ambiguous`, never `Paid`. `InitiationType` has `Redirect` (`redirect`) and `FormPost` (`form_post`). `RefundStatus` has `Completed` and `Failed`.

## Driver methods

Every driver implements `Novasemantics\Payngin\Contracts\Gateway`:

```php
$driver->name(): string
$driver->capabilities(): Capabilities
$driver->supports(string $capability): bool
$driver->createPayment(PaymentRequest $request): Initiation
$driver->verify(Request $request, ?Money $amount = null): PaymentResult
$driver->lookup(string $id, ?Money $amount = null): PaymentResult
```

Drivers with refunds additionally implement `Novasemantics\Payngin\Contracts\SupportsRefunds`:

```php
$driver->refund(string $transactionId, RefundRequest $request): RefundResult
```

Driver access through the manager:

```php
Payngin::driver('esewa');
Payngin::esewa();
Payngin::khalti();
Payngin::fonepay();
Payngin::connectips();
Payngin::available();
Payngin::capabilities('khalti');
Payngin::extend('custom', fn (Container $app, array $config): Gateway => new CustomDriver($config));
Payngin::forgetDrivers();
```

## Payment flow

### 1. Create a payment

```php
use Novasemantics\Payngin\Data\PaymentRequest;
use Novasemantics\Payngin\Facades\Payngin;
use Novasemantics\Payngin\Money\Money;

$initiation = Payngin::driver('esewa')->createPayment(
    PaymentRequest::make(Money::npr(150000), 'ORDER-1001-A1')
        ->description('Order 1001')
        ->customer('Sita Sharma', 'sita@example.com', '9800000000')
        ->returnUrl(route('payments.callback', ['gateway' => 'esewa']))
);

// Save your payment attempt and provider reference before redirecting.
Payment::create([
    'gateway' => 'esewa',
    'reference' => $initiation->reference,
    'gateway_reference' => $initiation->gatewayReference,
    'amount' => 150000,
    'status' => 'pending',
]);

return $initiation->toResponse($request);
```

Reference rules differ per provider: eSewa allows `A-Z`, `a-z`, `0-9` and `-`; Fonepay requires 3–25 characters; ConnectIPS allows up to 20 characters. A per-attempt reference such as `ORDER-1001-A1` works for all drivers.

### 2. Verify the callback

Register your own callback route and pass the incoming request to `verify()`:

```php
use Illuminate\Http\Request;
use Novasemantics\Payngin\Enums\PaymentStatus;
use Novasemantics\Payngin\Exceptions\InvalidCallbackException;
use Novasemantics\Payngin\Exceptions\VerificationTransportException;
use Novasemantics\Payngin\Facades\Payngin;

Route::get('/payments/callback/{gateway}/{payment}', function (Request $request, string $gateway, Payment $payment) {
    // For Khalti, require the callback pidx to match the pidx stored at initiation.
    if ($gateway === 'khalti' && ! hash_equals((string) $payment->gateway_reference, (string) $request->query('pidx'))) {
        abort(400);
    }

    try {
        $result = Payngin::driver($gateway)->verify($request, $payment->money());
    } catch (InvalidCallbackException $exception) {
        return redirect()->route('orders.show', $payment->order)
            ->with('error', 'The payment callback could not be verified.');
    } catch (VerificationTransportException $exception) {
        // Keep the payment pending and retry with lookup().
        return redirect()->route('orders.show', $payment->order)
            ->with('error', 'Could not confirm with the gateway right now.');
    }

    if ($result->amount !== null && ! $result->amount->equals($payment->money())) {
        // Do not fulfil on an amount mismatch.
        $payment->update(['status' => PaymentStatus::Ambiguous, 'response_payload' => $result->raw]);

        return redirect()->route('orders.show', $payment->order)->with('error', 'Payment amount mismatch.');
    }

    $payment->update([
        'status' => $result->status,
        'transaction_id' => $result->transactionId ?? $payment->transaction_id,
        'gateway_status' => $result->gatewayStatus,
        'failure_reason' => $result->failureReason,
        'response_payload' => $result->raw,
    ]);

    return redirect()->route('orders.show', $payment->order);
})->name('payments.callback');
```

`Payment $payment` route binding is illustrative. Resolve the payment attempt from your own storage using a value you control (for example, a route key stored on the attempt), not from callback parameters such as `purchase_order_id`.

`verify()` always confirms with the provider server-side. A redirect back to your URL is not proof of payment.

### 3. Look up a payment later

```php
use Novasemantics\Payngin\Exceptions\VerificationTransportException;
use Novasemantics\Payngin\Facades\Payngin;

try {
    $result = Payngin::driver($payment->gateway)
        ->lookup($payment->lookupReference(), $payment->money());
} catch (VerificationTransportException $exception) {
    // Keep the payment pending; retry later.
}
```

Use the stored `gateway_reference` (`pidx` for Khalti) when present, otherwise your reference. `$initiation->lookupReference()` returns this same value.

| Driver | `lookup($id, $amount)` |
|---|---|
| eSewa | `$id` = your reference; `$amount` required |
| Khalti | `$id` = `pidx`; `$amount` ignored |
| Fonepay | `$id` = PRN; `$amount` required; needs txnVerification username/password |
| ConnectIPS | `$id` = TXNID; `$amount` required |

### 4. Refund a payment (Khalti)

```php
use Novasemantics\Payngin\Contracts\SupportsRefunds;
use Novasemantics\Payngin\Data\RefundRequest;
use Novasemantics\Payngin\Facades\Payngin;
use Novasemantics\Payngin\Money\Money;

$driver = Payngin::driver('khalti');

if ($driver instanceof SupportsRefunds) {
    $refund = $driver->refund(
        $payment->transaction_id,
        RefundRequest::make(Money::npr(50000))->reason('Customer request')
    );

    if ($refund->isCompleted()) {
        $payment->update(['refund_status' => 'completed']);
    }
}
```

`RefundRequest::mobile('9800000000')` requests a bank refund instead of a wallet refund. Pass the provider `transaction_id` from a completed verification or lookup. Only Khalti supports API refunds; eSewa, Fonepay and ConnectIPS refunds are handled in the provider dashboard.

## Provider notes

### eSewa ePay v2

Environment:

```dotenv
ESEWA_ENVIRONMENT=sandbox   # sandbox (default) | live
ESEWA_PRODUCT_CODE=EPAYTEST
ESEWA_SECRET_KEY=
# ESEWA_FORM_URL=
# ESEWA_STATUS_URL=
```

- `createPayment()` requires a valid `reference` and both `successUrl` and `failureUrl` (`returnUrl()` sets both).
- `option('properties', ['name' => '...', 'mobile_number' => '...'])` adds up to three `properties[...]` fields.
- `verify()` requires the Base64 `data` query parameter. A failed or cancelled payment returns to `failureUrl` without `data`; catch `InvalidCallbackException` and call `lookup($reference, $payment->money())`.
- `lookup()` requires the amount. The status API accepts both integer and two-decimal `total_amount` values; responses may format amounts like `"1,000.0"` and the driver normalizes them.
- No refunds.

Note: `rc-epay.esewa.com.np` / `rc.esewa.com.np` were unreachable from one development network during verification; the production form host rejects `EPAYTEST`, while the production status API accepts it. Endpoints can be overridden with `ESEWA_FORM_URL` and `ESEWA_STATUS_URL`.

### Khalti KPG-2

Environment:

```dotenv
KHALTI_ENVIRONMENT=sandbox   # sandbox (default) | live
KHALTI_SECRET_KEY=
PAYNGIN_WEBSITE_URL=https://your-app.test
# KHALTI_BASE_URL=
```

- Minimum amount is 1000 paisa (Rs 10), configurable with `min_amount_paisa`.
- `createPayment()` requires `successUrl` or `failureUrl` (`returnUrl()` sets both). It returns a redirect initiation with `gatewayReference = pidx`.
- Optional fields: `amount_breakdown` (array), `product_details` (array) and `merchant_fields` (array whose keys start with `merchant_` and have scalar values).
- `verify()` requires the `pidx` query parameter and confirms via Khalti's lookup API.
- Save `gatewayReference` and require the callback `pidx` to match that stored value before applying a result. The callback's `purchase_order_id` is not authenticated; lookup proves the `pidx` was paid, not which order it belongs to.
- Check that `$result->amount` matches your stored payment amount before fulfilling.
- `lookup()` takes a `pidx` and ignores the amount.
- Refunds: `refund()` sends an integer paisa amount; full and partial refunds are supported. After a full refund, a lookup may return `status: Completed` with `refunded: true`, which the driver maps to `PaymentStatus::Refunded`. Partial refund state is not exposed by Khalti's pidx lookup; track it from your refund result.

### Fonepay Web (PG)

Environment:

```dotenv
FONEPAY_ENVIRONMENT=sandbox   # sandbox (default) | live
FONEPAY_MERCHANT_CODE=
FONEPAY_SECRET_KEY=
FONEPAY_USERNAME=
FONEPAY_PASSWORD=
# FONEPAY_CLIENT_API_BASE_URL=
# FONEPAY_MERCHANT_API_BASE_URL=
FONEPAY_VERIFICATION_MODE=auto
```

- `createPayment()` returns a signed GET redirect URL. `reference` becomes `PRN` and must be 3–25 characters.
- `successUrl` or `failureUrl` is required (`returnUrl()` sets both). `option('remarks2', '...')` sets `R2` (max 50 characters); `description` sets `R1` (max 160 characters).
- `FONEPAY_VERIFICATION_MODE` is `auto`, `txn_verification` or `legacy`. `auto` uses txnVerification when username and password are configured, otherwise legacy.
- `verify()` validates the signed response `DV` and then performs server-side verification. The amount is taken from the `$amount` argument when provided, otherwise from the callback `R_AMT`.
- `lookup()` requires the amount and txnVerification credentials.
- Legacy verification requires `UID` and `BC` callback fields and returns XML from `verificationMerchant`.
- No refunds.
- The production txnVerification host is `https://merchantapi.fonepay.com`. If onboarding supplies a different dev txnVerification host, set `FONEPAY_MERCHANT_API_BASE_URL`.

### ConnectIPS

Environment:

```dotenv
CONNECTIPS_ENVIRONMENT=sandbox   # sandbox (default) | live
CONNECTIPS_BASE_URL=https://uat.connectips.com   # live: https://login.connectips.com
CONNECTIPS_MERCHANT_ID=
CONNECTIPS_APP_ID=
CONNECTIPS_APP_NAME=
CONNECTIPS_PASSWORD=
CONNECTIPS_PFX_PATH=
CONNECTIPS_PFX_PASSWORD=
# CONNECTIPS_PRIVATE_KEY_PATH=
```

- `createPayment()` returns a signed `form_post` initiation for `{base_url}/connectipswebgw/loginpage`. `reference` must be at most 20 characters.
- `option('remarks', '...')` and `option('particulars', '...')` override the default remarks/particulars (limits 50 and 100 characters).
- ConnectIPS redirects only to the static success/failure URLs registered with NCHL and appends `?TXNID=<reference>`.
- Both `verify()` and `lookup()` require the payment amount because the callback carries no amount.
- Live requires an explicit `CONNECTIPS_BASE_URL`; production base URL is `https://login.connectips.com`.
- Signing uses `CONNECTIPS_PFX_PATH` + `CONNECTIPS_PFX_PASSWORD`, or `CONNECTIPS_PRIVATE_KEY_PATH` for a PEM private key. A PFX exported with OpenSSL 3 default AES encryption may fail `openssl_pkcs12_read`; export with legacy PBE options or use a PEM key.
- No refunds.

## Error handling

| Exception | When it is thrown | What to do |
|---|---|---|
| `InvalidPaymentRequestException` | Invalid `PaymentRequest`, option or missing required amount | Fix the request before calling the driver |
| `InitiationFailedException` | Provider rejects initiation or cannot be reached | Mark the attempt failed or retry; do not send the customer to a broken URL |
| `DriverNotFoundException` | Unknown driver name | Use a configured/built-in driver name |
| `DriverNotConfiguredException` | Missing or invalid driver config | Add the missing environment values |
| `InvalidCallbackException` | Malformed callback, missing fields or mismatched merchant/product/reference | Do not fulfil the order; log and investigate |
| `InvalidSignatureException` | Callback signature/DV verification failed (subclass of `InvalidCallbackException`) | Do not fulfil the order |
| `VerificationTransportException` | Provider unreachable or returned an unusable response during `verify()`/`lookup()` | Keep the payment pending and retry with `lookup()` |
| `RefundFailedException` | Provider unreachable during `refund()` | Check the dashboard/support; retry deliberately |
| `UnsupportedCurrencyException` | A non-NPR `Money` is passed to a driver | Only NPR is supported |

Exceptions described as transport failures are not proof that a payment failed. Keep the payment pending and retry status lookup.

## Custom drivers

Register a custom driver with `extend()`. The creator receives the Laravel container and the driver config array and must return a `Gateway` instance:

```php
use Illuminate\Contracts\Container\Container;
use Novasemantics\Payngin\Contracts\Gateway;
use Novasemantics\Payngin\Facades\Payngin;

Payngin::extend('custom', function (Container $app, array $config): Gateway {
    return new CustomGateway($config);
});
```

## Demo application

A working Laravel storefront using this package, including its own payment/refund tables, callback route, Blade checkout and JSON API, is available at [novasemantics/payngin-demo](https://github.com/novasemantics/payngin-demo).

## Notes

- No database, models, migrations, routes, controllers, events, commands or webhooks are included.
- No QR or payment-link support.
- Refunds are available only for Khalti; other gateways must be refunded through the provider dashboard.
- NPR only.
- Run package checks with:

```bash
composer test
composer ci
```

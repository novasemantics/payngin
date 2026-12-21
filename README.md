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

A stateless Laravel payment SDK for **eSewa**, **Khalti**, **Fonepay**, **ConnectIPS** and **Stripe**.

Payngin signs provider requests, verifies callbacks, looks up payment statuses and processes refunds. It does not store data, register routes, or manage your application's orders or status transitions.

Published on Packagist: [novasemantics/payngin](https://packagist.org/packages/novasemantics/payngin).

## Setup

Requires PHP 8.3+ and Laravel 12 or 13.

```bash
composer require novasemantics/payngin
```

Optionally publish the configuration file:

```bash
php artisan vendor:publish --tag=payngin-config
```

The service provider and `Payngin` facade are discovered automatically.

```php
use Novasemantics\Payngin\Facades\Payngin;

$initiation = Payngin::stripe()->createPayment($paymentRequest);
```

Payngin has no default gateway. Always choose one explicitly:

```php
Payngin::driver('khalti');   // or Payngin::khalti()
Payngin::esewa();
Payngin::fonepay();
Payngin::connectips();
Payngin::stripe();
```

## Documentation

### How to use it

#### 1. Create a payment

Build a `PaymentRequest` and pass it to a driver. Save `$initiation->referenceId` before redirecting the customer.

```php
use Novasemantics\Payngin\Data\PaymentRequest;
use Novasemantics\Payngin\Facades\Payngin;
use Novasemantics\Payngin\Money\Money;

$request = PaymentRequest::make(Money::npr(150000))
    ->description('Order 1001')
    ->customer('Sita Sharma', 'sita@example.com', '9800000000')
    ->returnUrl(route('payments.callback', ['gateway' => 'khalti']));

$initiation = Payngin::khalti()->createPayment($request);

Payment::create([
    'gateway' => 'khalti',
    'reference_id' => $initiation->referenceId,
    'amount' => 150000,
    'status' => 'pending',
]);

return $initiation->toResponse($request);
```

`Initiation::toResponse($request)` returns a redirect, an auto-submitting form, or JSON when the request expects JSON.

#### 2. Verify the callback

Register your own callback route and pass the provider callback request to `verify()`.

```php
use Illuminate\Http\Request;
use Novasemantics\Payngin\Enums\PaymentStatus;
use Novasemantics\Payngin\Exceptions\InvalidCallbackException;
use Novasemantics\Payngin\Exceptions\VerificationTransportException;
use Novasemantics\Payngin\Facades\Payngin;

Route::get('/payments/callback/{gateway}/{payment}', function (Request $request, string $gateway, Payment $payment) {
    // Bind provider callback IDs to the values stored at initiation.
    if ($gateway === 'khalti' && ! hash_equals((string) $payment->reference_id, (string) $request->query('pidx'))) {
        abort(400);
    }

    if ($gateway === 'stripe' && ! hash_equals((string) $payment->reference_id, (string) $request->query('session_id'))) {
        abort(400);
    }

    try {
        $result = Payngin::driver($gateway)->verify($request, $payment->money());
    } catch (InvalidCallbackException $exception) {
        // Invalid or failed callback; do not fulfil.
        return redirect()->route('orders.show', $payment->order)->with('error', $exception->getMessage());
    } catch (VerificationTransportException $exception) {
        // Provider unreachable; keep pending and retry lookup later.
        return redirect()->route('orders.show', $payment->order)->with('error', 'Could not confirm with the gateway right now.');
    }

    if ($result->amount !== null && ! $result->amount->equals($payment->money())) {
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

`verify()` always confirms with the provider server-side. A browser redirect alone is never proof of payment.

#### 3. Look up a status

```php
$result = Payngin::driver($payment->gateway)
    ->lookup($payment->reference_id, $payment->money());
```

`$initiation->referenceId` is the single reference to store for callbacks, lookups, and matching `PaymentResult::$referenceId`. Every lookup call passes `lookup($referenceId, $amount)`; gateways that do not need the amount for lookup (Khalti, Stripe) ignore it.

### Reference IDs

Payngin uses one lookup/reference id:

- `Initiation::$referenceId` is generated by the driver for eSewa, Fonepay and ConnectIPS, and is the provider's id for Khalti (`pidx`) and Stripe (`cs_...`).
- `PaymentResult::$referenceId` is the same id after `verify()` or `lookup()`.
- `PaymentResult::$transactionId` is the provider's completed transaction id when available (Khalti `transaction_id`; Stripe PaymentIntent `pi_...`), used for refunds.

### Objects and return types

All DTOs are immutable classes under `Novasemantics\Payngin\Data` and `Novasemantics\Payngin\Money`.

#### `Money`

Amounts are integer **minor units** for the payment currency.

```php
use Novasemantics\Payngin\Money\Currency;
use Novasemantics\Payngin\Money\Money;
use Novasemantics\Payngin\Support\AmountParser;

Money::npr(150050);                         // NPR 1,500.50
Money::of(150050, Currency::USD);           // USD 1,500.50
AmountParser::toMoney('1500.50', Currency::EUR);

Money::npr(150050)->amount();               // 150050
Money::npr(150050)->format();               // "NPR 1,500.50"
Money::npr(150050)->toDecimalString();      // "1500.50"
```

Supported currencies:

| Currency | Symbol | Decimals |
|---|---|---|
| NPR | NPR | 2 |
| INR | ₹ | 2 |
| USD | $ | 2 |
| EUR | € | 2 |
| GBP | £ | 2 |
| AUD | A$ | 2 |
| CAD | C$ | 2 |
| SGD | S$ | 2 |
| AED | AED | 2 |
| JPY | ¥ | 0 |

The Nepali gateways accept NPR only. Stripe accepts all listed currencies.

#### `PaymentRequest`

| Property / method | Type | Description |
|---|---|---|
| `amount` | `Money` | Positive amount in minor units |
| `description` | `?string` | Product or order description |
| `customer` | `?Customer` | Optional name, email and phone |
| `successUrl` / `failureUrl` | `?string` | Return URLs |
| `options` | `array` | Driver-specific options |
| `PaymentRequest::make(Money $amount)` | | Create a request |
| `description(string)` | | Set description |
| `customer(?string $name, ?string $email, ?string $phone)` | | Set customer details |
| `withCustomer(Customer)` | | Set a `Customer` object |
| `returnUrl(string)` | | Set both return URLs |
| `successUrl(string)` / `failureUrl(string)` | | Set one return URL |
| `option(string $key, mixed $value)` / `options(array)` | | Set driver options |

Invalid input throws `InvalidPaymentRequestException`.

#### `Initiation` (returned by `createPayment()`)

| Property / method | Type | Description |
|---|---|---|
| `type` | `InitiationType` | `Redirect` (`redirect`) or `FormPost` (`form_post`) |
| `referenceId` | `string` | Canonical lookup reference for this payment attempt |
| `url` | `?string` | Redirect URL or form action |
| `fields` | `array<string, string>` | Form fields for `form_post` initiations |
| `toArray()` / `jsonSerialize()` | `array` | Serialisable initiation payload |
| `toResponse($request)` | `Response` | Redirect/form/JSON response for your controller |

What each gateway returns:

| Gateway | Type | `referenceId` |
|---|---|---|
| eSewa | `form_post` | Driver-generated 16-character ID, sent as `transaction_uuid` |
| Khalti | `redirect` | Khalti `pidx` |
| Fonepay | `redirect` | Driver-generated 16-character PRN |
| ConnectIPS | `form_post` | Driver-generated 16-character TXNID |
| Stripe | `redirect` | Checkout Session `cs_...` |

#### `PaymentResult` (returned by `verify()` and `lookup()`)

| Property / method | Type | Description |
|---|---|---|
| `status` | `PaymentStatus` | Normalised payment status |
| `amount` | `?Money` | Provider-reported amount when available |
| `referenceId` | `?string` | Canonical reference id (matches `Initiation::$referenceId`) |
| `transactionId` | `?string` | Provider transaction id (PaymentIntent for Stripe) |
| `gatewayStatus` | `?string` | Raw provider status |
| `raw` | `array` | Raw provider response |
| `failureReason` | `?string` | Normalised failure/review reason |
| `isPaid()` | `bool` | True only for `Paid` |

`PaymentStatus` values: `Pending`, `Paid`, `Failed`, `Canceled`, `Expired`, `Ambiguous`, `PartiallyRefunded`, `Refunded`.

Helpers: `isPaid()`, `isPending()` (includes `Ambiguous`), `isFailure()` (`Failed`, `Canceled`, `Expired`), `isRefunded()`.

#### `RefundRequest` and `RefundResult`

```php
use Novasemantics\Payngin\Data\RefundRequest;
use Novasemantics\Payngin\Money\Money;

$refundRequest = RefundRequest::make(Money::npr(50000))
    ->reason('Customer request')
    ->mobile('9800000000'); // Khalti bank refund only
```

| Object | Properties / methods |
|---|---|
| `RefundRequest` | `amount` (`Money`), `reason` (`?string`), `mobile` (`?string`); `make()`, `reason()`, `mobile()` |
| `RefundResult` | `status` (`RefundStatus`: `Completed` or `Failed`), `amount`, `transactionId`, `gatewayStatus`, `raw`, `failureReason`; `isCompleted()` |

#### `Capabilities`

```php
$capabilities = Payngin::capabilities('khalti');

$capabilities->refunds;          // bool
$capabilities->partialRefunds;   // bool
$capabilities->statusLookup;     // bool
$capabilities->supports(Capability::REFUNDS);
$capabilities->toArray();        // ['refunds' => ..., 'partial_refunds' => ..., 'status_lookup' => ...]
```

`Payngin::available()` returns capabilities for configured gateways only. `Payngin::extend('custom', fn ($app, $config) => ...)` registers a custom driver.

### What each gateway provides

| Gateway | Driver | Currencies | Initiation | Refunds |
|---|---|---|---|---|
| eSewa ePay v2 | `esewa` | NPR | Signed `form_post` | No |
| Khalti KPG-2 | `khalti` | NPR | Redirect | Full + partial |
| Fonepay Web | `fonepay` | NPR | Signed redirect | No |
| ConnectIPS | `connectips` | NPR | RSA-signed `form_post` | No |
| Stripe | `stripe` | All listed | Checkout Session redirect | Full + partial |

#### eSewa

- Requires `successUrl` and `failureUrl` (`returnUrl()` sets both). The driver generates the `transaction_uuid` and returns it as `referenceId`.
- `option('properties', [...])` adds up to three custom properties.
- `verify()` requires the signed `data` query parameter. Failure returns carry no `data`; catch `InvalidCallbackException` and call `lookup($payment->reference_id, $payment->money())`.
- `lookup($referenceId, $amount)` uses the supplied amount in the status query.

#### Khalti

- Minimum amount is `min_amount_minor_units` (default `1000`, NPR 10).
- Requires `successUrl` or `failureUrl` (`returnUrl()` sets both).
- Supports `amount_breakdown`, `product_details` and `merchant_fields` options; `merchant_fields` keys must start with `merchant_`.
- `verify()` requires `pidx`; the callback `pidx` must match the stored `reference_id`.
- `lookup($referenceId, $amount)` takes the `pidx` and ignores the amount.
- Full and partial refunds use integer minor units. `mobile()` requests a bank refund.
- After a full refund, lookup can return `Completed` with `refunded: true`; Payngin maps it to `Refunded`. Partial-refund state is not exposed by Khalti lookup.

#### Fonepay

- Reference (`PRN`) must be 3–25 characters. `successUrl` or `failureUrl` is required.
- `option('remarks2', '...')` sets the secondary remark (max 50 characters).
- `FONEPAY_VERIFICATION_MODE`: `auto` (default), `txn_verification` or `legacy`.
- `verify()` validates the signed response `DV` and performs server-side verification.
- `lookup($referenceId, $amount)` uses the amount and requires txnVerification credentials (`FONEPAY_USERNAME`, `FONEPAY_PASSWORD`).

#### ConnectIPS

- Reference (`TXNID`) must be at most 20 characters.
- `option('remarks', '...')` (max 50) and `option('particulars', '...')` (max 100) override default descriptions.
- Only static success/failure URLs registered with NCHL are used; the callback carries `?TXNID=`.
- `verify()` requires the payment amount; `lookup($referenceId, $amount)` uses it in the validation request.
- Uses `CONNECTIPS_PFX_PATH` + `CONNECTIPS_PFX_PASSWORD`, or `CONNECTIPS_PRIVATE_KEY_PATH` for a PEM key.

#### Stripe

- Uses Stripe's REST API directly (`https://api.stripe.com/v1`) with `Authorization: Bearer <secret>`; **no Stripe SDK is required**.
- `createPayment()` creates a Checkout Session and returns its hosted URL and session id (`cs_...`).
- Supports all listed currencies. `option('metadata', [...])` adds scalar metadata; description max 250 characters.
- `verify()` requires `session_id` (query or route parameter) and retrieves the Checkout Session server-side. Bind it to your stored `reference_id`.
- `lookup($referenceId, $amount)` takes the Checkout Session id and ignores the amount.
- `transactionId` is the PaymentIntent id (`pi_...`) used for refunds.
- No webhooks are used; return verification/lookup is authoritative.

### Configuration

Environment values default to `sandbox`. Set the gateway environment to `live` for production, and use the matching live credentials.

```dotenv
# Sandbox defaults
ESEWA_ENVIRONMENT=sandbox
KHALTI_ENVIRONMENT=sandbox
FONEPAY_ENVIRONMENT=sandbox
CONNECTIPS_ENVIRONMENT=sandbox

# Production
ESEWA_ENVIRONMENT=live
KHALTI_ENVIRONMENT=live
FONEPAY_ENVIRONMENT=live
CONNECTIPS_ENVIRONMENT=live

# ConnectIPS production base URL is required
CONNECTIPS_BASE_URL=https://login.connectips.com
```

Stripe has no environment variable: use `sk_test_...` for test mode and `sk_live_...` for live mode.

| Gateway | Required variables | Optional variables |
|---|---|---|
| eSewa | `ESEWA_PRODUCT_CODE`, `ESEWA_SECRET_KEY` | `ESEWA_ENVIRONMENT` (`sandbox` default; `sandbox` or `live`), `ESEWA_FORM_URL`, `ESEWA_STATUS_URL` |
| Khalti | `KHALTI_SECRET_KEY`, `PAYNGIN_WEBSITE_URL` (or `APP_URL`) | `KHALTI_ENVIRONMENT` (`sandbox` default; `sandbox` or `live`), `KHALTI_BASE_URL`; config `min_amount_minor_units` |
| Fonepay | `FONEPAY_MERCHANT_CODE`, `FONEPAY_SECRET_KEY` | `FONEPAY_ENVIRONMENT` (`sandbox` default; `sandbox` or `live`), `FONEPAY_USERNAME`, `FONEPAY_PASSWORD`, `FONEPAY_VERIFICATION_MODE` (`auto` default; `auto`, `txn_verification` or `legacy`), `FONEPAY_CLIENT_API_BASE_URL`, `FONEPAY_MERCHANT_API_BASE_URL` |
| ConnectIPS | `CONNECTIPS_MERCHANT_ID`, `CONNECTIPS_APP_ID`, `CONNECTIPS_APP_NAME`, `CONNECTIPS_PASSWORD`, `CONNECTIPS_PFX_PATH` + `CONNECTIPS_PFX_PASSWORD` (or `CONNECTIPS_PRIVATE_KEY_PATH`) | `CONNECTIPS_ENVIRONMENT` (`sandbox` default; `sandbox` or `live`), `CONNECTIPS_BASE_URL` (sandbox default `https://uat.connectips.com`; live requires `https://login.connectips.com`) |
| Stripe | `STRIPE_SECRET_KEY` (or `STRIPE_SECRET`) | `STRIPE_BASE_URL` (default `https://api.stripe.com/v1`) |

Shared HTTP client settings:

```dotenv
PAYNGIN_HTTP_TIMEOUT=15
PAYNGIN_HTTP_CONNECT_TIMEOUT=5
```

An invalid environment or verification mode throws `DriverNotConfiguredException`. If configuration is cached with `php artisan config:cache`, run `php artisan config:clear` after changing environment variables.

### Refunds

Only drivers implementing `SupportsRefunds` can refund through the API: **Khalti** and **Stripe**. Other gateways must be refunded from the provider dashboard.

```php
use Novasemantics\Payngin\Contracts\SupportsRefunds;
use Novasemantics\Payngin\Data\RefundRequest;
use Novasemantics\Payngin\Facades\Payngin;
use Novasemantics\Payngin\Money\Currency;
use Novasemantics\Payngin\Money\Money;

$driver = Payngin::driver('stripe'); // or 'khalti'

if ($driver instanceof SupportsRefunds) {
    $refund = $driver->refund(
        $payment->transaction_id, // Stripe: PaymentIntent pi_...; Khalti: transaction_id
        RefundRequest::make(Money::of(5000, Currency::USD))->reason('Customer request')
    );

    if ($refund->isCompleted()) {
        // Mark the refund as completed in your own storage.
    }
}
```

- Refund amounts are integer minor units in the original currency.
- Khalti supports `RefundRequest::mobile()` for bank refunds; Stripe rejects a mobile number.
- Full and partial refunds are supported by both. Stripe sends `reason` only to your own code, not to Stripe.
- Check `$driver->capabilities()->refunds` or `$driver instanceof SupportsRefunds` before calling `refund()`.

### Errors

| Exception | Meaning |
|---|---|
| `InvalidPaymentRequestException` | Invalid request, option or missing required amount |
| `InitiationFailedException` | Provider rejected initiation or could not be reached |
| `DriverNotFoundException` | Unknown driver name |
| `DriverNotConfiguredException` | Missing or invalid driver configuration |
| `InvalidCallbackException` | Malformed or mismatched callback |
| `InvalidSignatureException` | Callback signature/DV verification failed |
| `VerificationTransportException` | Provider lookup/verification unreachable; keep pending and retry |
| `RefundFailedException` | Provider refund transport failure |
| `UnsupportedCurrencyException` | Driver does not support the payment currency |

A transport failure does not mean the payment failed. Keep the payment pending and call `lookup($payment->reference_id, $payment->money())` later.

## Demo

A demo Laravel storefront using this package is available at [novasemantics/payngin-demo](https://github.com/novasemantics/payngin-demo).

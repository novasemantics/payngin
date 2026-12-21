# Contributing

Thanks for contributing to `novasemantics/payngin`. This package is a stateless Laravel
payment SDK: it creates payments, verifies callbacks, looks up statuses, and refunds where
supported. It does not persist data, register routes, emit events, or handle statuses.

## Requirements

- PHP 8.3+ with the `openssl` extension (ConnectIPS signing, HMAC helpers)
- Composer 2

## Setup

```bash
composer install
```

No database, `.env`, or application bootstrap is required; tests use Orchestra Testbench.

## Quality gates

```bash
composer test        # Pest
composer lint        # Pint, check only
composer lint:fix    # Pint, apply fixes
composer analyse     # PHPStan (Larastan) level 8 on src/
composer ci          # validate + lint + analyse + test
```

Run `composer ci` before opening a pull request. A change is not complete until it passes
on the supported PHP versions (8.3, 8.4, 8.5).

## Architecture rules

- **Stateless.** Drivers never write to a database, cache, session, or log. No models,
  migrations, routes, controllers, commands, events, webhooks, or QR features.
- **One contract.** Every driver implements `Contracts\Gateway` (via `Contracts\Driver`)
  and returns `Initiation`, `PaymentResult`, or `RefundResult`.
- **Money is integers.** Amounts are `Money` in minor units (paisa). No floats, bcmath,
  or `number_format` in `src/`.
- **Provider quirks stay in drivers.** Shared code (`Data`, `Money`, `Support`, manager)
  must remain provider-agnostic.
- **Verify server-side.** Never report `Paid` from a browser payload alone; confirm with
  the provider and check amount/currency/reference.
- **Honest capabilities.** Advertise refunds/partial refunds/status lookup only when
  implemented. Unsupported operations throw the documented exceptions.
- **No secrets in errors.** Never include keys, passwords, signatures, or PFX passwords in
  exception messages or test output.
- **Strict types.** Every file in `src/` starts with `declare(strict_types=1);`. DTOs are
  `final readonly`; configuration is read through `Support\DriverConfig`.

Architecture tests enforce several of these rules; do not weaken them to make a change
pass.

## Adding a driver

1. **Research first.** Collect the initiation endpoint/fields, signature algorithm and
   exact signed string, callback parameters, status endpoint, status vocabulary, limits,
   date formats, and refund API. Record findings in `docs/providers/` and list open
   questions instead of guessing.
2. **Extend the toolkit.** Create `src/Drivers/<Name>/<Name>Driver.php` extending
   `Drivers\AbstractDriver`. Add a signer class if the provider needs one.
3. **Implement the contract.** `createPayment()`, `verify()`, and `lookup()`; implement
   `Contracts\SupportsRefunds` only if the provider has a documented refund API.
   Override `supportedCurrencies()`, `minAmount()`/`maxAmount()`,
   `supportsPartialRefunds()`, or `statusLookup()` as needed.
4. **Validate input early.** Use `assertCurrency()`, `assertAmountWithinBounds()`,
   `ensureMaxLength()`, and `InvalidPaymentRequestException::forField()` so failures are
   clear before any HTTP call.
5. **Wire configuration.** Add a `drivers.<name>` block to `config/payngin.php`, read it
   with `DriverConfig` (`requireString()`, `string()`, `bool()`, `array()`), and document
   the environment variables in `.env.example`.
6. **Register it.** Add the driver to `Payngin::BUILT_IN_DRIVERS` (class name resolution)
   and update the facade docblock if it should have a fluent accessor. Custom drivers can
   also be added with `Payngin::extend()`.
7. **Test it.** Use `Http::fake()` with request/response fixtures and signature vectors.
   Cover happy paths, forged/tampered callbacks, missing fields, transport failures,
   malformed responses, status mappings, amount/currency limits, and field lengths. Never
   call live sandbox APIs in CI.
8. **Document it.** Update `docs/`, the capability matrix, and `CHANGELOG.md`. Note any
   unverified behavior explicitly.

## Pull requests

- Keep changes focused; separate refactors from behavior changes.
- Add or update tests for every behavior change.
- Update `PLAN.md` status/log and `CHANGELOG.md` when the public surface changes.
- Describe verification performed (commands and results) in the PR description.

## Security

Do not report security issues in public issues or pull requests. See
[SECURITY.md](SECURITY.md).

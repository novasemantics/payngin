# Changelog

All notable changes to `novasemantics/payngin` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and this
project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

Planned release: `1.0.0-rc.1`. The package was reworked into a stateless, Stripe-like
SDK. The previous stateful surface (persistence, routes, events, commands, webhooks, QR)
is not part of this release and there is no upgrade path from it; install fresh.

### Added

- Stateless gateway SDK: `createPayment()`, `verify()`, and `lookup()` via the
  `Gateway`/`Driver` contracts. No database, models, migrations, routes, controllers,
  commands, events, or automatic status handling.
- `Payngin` manager with explicit, name-based driver resolution (`driver(string $name)`),
  cached instances, `available()`, `capabilities(string $name)`, `extend()`,
  `forgetDrivers()`, and fluent accessors (`Payngin::esewa()`, `Payngin::khalti()`,
  `Payngin::fonepay()`, `Payngin::connectips()`).
- Money kernel: immutable `Money` over integer minor units, `Currency` (NPR), and
  `MoneyFormatter`; `Support\AmountParser` for decimal-string parsing.
- DTOs: `PaymentRequest` with immutable builders, `Customer`, `Initiation` (redirect or
  form POST, `Responsable`/`JsonSerializable`), `PaymentResult`, `RefundRequest`,
  `RefundResult`, and `Capabilities`.
- Drivers: eSewa ePay v2, Khalti KPG-2 (including refunds), Fonepay Web (PG) with
  `auto`/`txn_verification`/`legacy` verification, and ConnectIPS (NCHL).
- Capability reporting via `Capabilities` and `Support\Capability`, with
  `SupportsRefunds` for providers that support refunds.
- Clear exception hierarchy: `InvalidPaymentRequestException`, `InvalidCallbackException`,
  `InvalidSignatureException`, `VerificationTransportException`,
  `InitiationFailedException`, `DriverNotFoundException`,
  `DriverNotConfiguredException`, `UnsupportedCapabilityException`,
  `UnsupportedCurrencyException`, `RefundNotSupportedException`,
  `RefundFailedException`.
- `payngin::form-post` auto-submit view used by `Initiation::toResponse()`.
- Publishable config (`payngin-config`) with eSewa, Khalti, Fonepay, and ConnectIPS
  settings plus shared HTTP timeouts.

### Changed

- Currency is supplied per payment through `Money`/`PaymentRequest`; there is no currency
  setting in `config/payngin.php`.
- No default driver: `config/payngin.php` has no `default` key, there is no
  `PAYNGIN_DRIVER` environment variable, and every `driver()`/`capabilities()` call must
  name a gateway. Fluent accessors are available as shortcuts.
- Callback and status handling belong to the consuming application; the SDK only verifies
  callbacks and looks up provider status.
- `PaymentStatus` helpers describe provider state only (`isPaid`, `isPending`,
  `isFailure`, `isRefunded`); the SDK never transitions consumer state.
- Package requires Laravel 12–13 and PHP 8.3+.

### Removed

- Models, migrations, factories, and the `HasPayments` concern.
- Routes, callback controllers, and callback URL resolution.
- Lifecycle actions, `PaymentStateMachine`, package events/listeners, and automatic
  status transitions.
- `payngin:reconcile`, `payngin:install`, and `payngin:doctor` commands.
- Webhook support (contracts, DTOs, ingestion, controller, config).
- QR support (DTOs, actions, contracts, config, tests, docs).
- Manager methods `pay()`, `handleCallback()`, and `callbackUrl()`.
- `PaymentMismatchException`, `InvalidStateTransitionException`,
  `RefundAmountExceedsPaymentException`, `InvalidWebhookSignatureException`,
  `CallbackUrlNotConfiguredException`, and `PaymentNotFoundForCallbackException`.
- `InitiationType::Qr` and `RefundStatus::Pending`.
- `getDefaultDriver()`, the `payngin.default` config key, and `PAYNGIN_DRIVER`.

### Fixed

- eSewa callback verification always confirms with the status API instead of trusting the
  callback payload; a failure return without `data` now raises a clear
  `InvalidCallbackException` directing consumers to `lookup()`.
- Fonepay callback DV and txnVerification requests use exact field order, uppercase
  comparison, and the documented JSON body; legacy XML parsing disables network access
  and external entities.
- ConnectIPS detects reference mismatches and returns `Ambiguous` instead of success.
- Khalti refunds send amounts in paisa and handle partial refunds. Live sandbox verification
  (2026-12-21) confirmed integer paisa for partial/full refunds and that a full-refunded
  lookup returns `Completed` with `refunded: true`, which is now mapped to
  `PaymentStatus::Refunded`. Partial-refund state is still not exposed by Khalti's pidx lookup.
- ConnectIPS certificate-opening failures now mention the OpenSSL 3 AES PFX limitation and
  the legacy-export / `private_key_path` alternatives.

### Security

- Secrets are read from environment variables and are never included in exception
  messages or logs.
- Fonepay callback DV comparisons use constant-time comparison (`hash_equals`);
  ConnectIPS signatures are verified with OpenSSL in tests.
- Callback verification always happens server-side before a payment is reported as paid.

Earlier internal snapshots (Phases 1–2) used a stateful architecture and were never
released; they are superseded by the stateless rework above.

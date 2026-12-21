# Security Policy

## Supported versions

| Version | Supported |
|---|---|
| 0.2.x | Yes |
| 0.1.x | No — superseded by 0.2.0 |
| < 0.1 | No — internal snapshots of a superseded architecture |

Security fixes are made against the current 0.2.x line.

## Reporting a vulnerability

Please report suspected vulnerabilities **privately**:

1. Open a private security advisory on the package repository (GitHub → Security →
   Advisories). This is the preferred channel.
2. If advisories are unavailable, contact the maintainers directly through the contact
   details on the repository profile. Do not open a public issue.

Include the affected version/commit, a description of the issue, reproduction steps or a
proof of concept, and the impact you believe it has. Avoid including real merchant
credentials, private keys, or customer data.

We will acknowledge the report, investigate, and coordinate a fix and disclosure timeline
with you. Please give us a reasonable window to release a fix before public disclosure.

## Scope

In scope:

- Signature generation/verification and callback verification in the bundled drivers.
- Handling of secrets (API keys, Khalti secret key, Fonepay credentials, ConnectIPS
  PFX/private key passwords) by the SDK.
- Amount, currency, and reference validation that could cause a payment to be reported as
  paid incorrectly.
- Transport handling that could leak credentials or accept unverified provider responses.

Out of scope:

- The consuming application: route protection, authentication/authorization, persistence,
  idempotency, order fulfilment, and how it reacts to `PaymentResult`/`PaymentStatus`.
- Compromise of a payment provider or the consumer's hosting environment.
- Credentials committed to a consumer's `.env`, repository, or logs.
- Endpoint overrides (`*_FORM_URL`, `*_STATUS_URL`, `*_BASE_URL`,
  `*_API_BASE_URL`) pointed at untrusted hosts — these are trusted configuration.
- The demo application in `payngin-demo`, which is a reference implementation.

## Design notes

**Stateless by design.** The SDK stores nothing: no database, models, migrations, cache,
or logs of payment payloads. There is no stored data to leak from the package, and no
package-side replay protection to bypass — idempotency and fulfilment are the consumer's
responsibility.

**No secret logging.** Secrets are read from configuration/environment and sent only to
the provider. Exception messages never include API keys, passwords, signatures, or PFX
passwords; driver failures describe the operation and a sanitized reason.

**Server-side verification only.** `verify()` never trusts browser-supplied status. eSewa
callbacks are checked against the status API, Khalti uses the lookup endpoint, Fonepay
validates the callback DV and then calls txnVerification (or the legacy verification
endpoint), and ConnectIPS calls `validatetxn`. Fonepay DV checks use constant-time
comparison (`hash_equals`) and ConnectIPS tokens are verified with OpenSSL.

**Signed callbacks.** Consumers should treat a callback as a hint to verify, not proof of
payment. The SDK exposes `verify()` and `lookup()`; `PaymentStatus::Paid` is only returned
after provider confirmation. Unrecognized or contradictory provider responses map to
`PaymentStatus::Ambiguous` rather than success.

**User-owned status handling.** The SDK does not transition statuses, emit events, or
guard against duplicate callbacks. Consumers must persist results, handle retries and
duplicates idempotently, and decide when an order is fulfilled. The demo app shows the
intended pattern.

**Input hardening.** Request DTOs reject non-positive amounts, empty references, and
non-HTTP(S) URLs. Drivers enforce provider limits (reference length/charset, remarks,
amount bounds) and supported currency before any network call.

**Key material.** ConnectIPS signing accepts a PFX (path + password) or a PEM private key
path. Keep these files outside the web root with restrictive permissions. Prefer
environment-specific paths and never commit real certificates; test fixtures in
`tests/Fixtures/connectips` are self-signed and test-only.

**Transport.** HTTPS is required for success/failure URLs and provider endpoints. The
shared Laravel HTTP client uses configured connect/read timeouts; transport failures raise
`VerificationTransportException` (verification) or `InitiationFailedException`
(initiation) instead of being treated as payment outcomes.

## Removed attack surface

The package no longer ships routes, controllers, webhook ingestion, QR endpoints, or a
reconciliation command. There is no package-owned HTTP endpoint to secure. Consumers
should still protect their own callback routes (rate limiting, validating the gateway and
order reference, and verifying before fulfilling).

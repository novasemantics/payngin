<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Drivers\Stripe;

use Illuminate\Http\Request;
use Novasemantics\Payngin\Contracts\SupportsRefunds;
use Novasemantics\Payngin\Data\Initiation;
use Novasemantics\Payngin\Data\PaymentRequest;
use Novasemantics\Payngin\Data\PaymentResult;
use Novasemantics\Payngin\Data\RefundRequest;
use Novasemantics\Payngin\Data\RefundResult;
use Novasemantics\Payngin\Drivers\AbstractDriver;
use Novasemantics\Payngin\Enums\PaymentStatus;
use Novasemantics\Payngin\Enums\RefundStatus;
use Novasemantics\Payngin\Exceptions\InitiationFailedException;
use Novasemantics\Payngin\Exceptions\InvalidCallbackException;
use Novasemantics\Payngin\Exceptions\InvalidPaymentRequestException;
use Novasemantics\Payngin\Exceptions\RefundFailedException;
use Novasemantics\Payngin\Exceptions\VerificationTransportException;
use Novasemantics\Payngin\Money\Currency;
use Novasemantics\Payngin\Money\Money;
use Novasemantics\Payngin\Support\DriverConfig;
use Throwable;

final class StripeDriver extends AbstractDriver implements SupportsRefunds
{
    private const string BASE_URL = 'https://api.stripe.com/v1';

    private readonly string $baseUrl;

    public function __construct(DriverConfig $config)
    {
        parent::__construct($config);

        $this->config->requireString('secret_key');
        $this->baseUrl = rtrim($this->config->string('base_url') ?? self::BASE_URL, '/');
    }

    public function createPayment(PaymentRequest $request): Initiation
    {
        $this->assertCurrency($request->amount);
        $this->assertAmountWithinBounds($request->amount);
        $this->ensureMaxLength($request->reference, 200, 'reference');

        $successUrl = $request->successUrl ?? $request->failureUrl;
        $cancelUrl = $request->failureUrl ?? $request->successUrl;

        if ($successUrl === null) {
            throw InvalidPaymentRequestException::forField('successUrl', 'Stripe requires successUrl (or returnUrl).');
        }

        if ($cancelUrl === null) {
            $cancelUrl = $successUrl;
        }

        $productName = $request->description ?? $request->reference;
        $this->ensureMaxLength($productName, 250, 'description');

        $payload = [
            'mode' => 'payment',
            'success_url' => $this->withSessionIdPlaceholder($successUrl),
            'cancel_url' => $cancelUrl,
            'line_items' => [
                [
                    'price_data' => [
                        'currency' => strtolower($request->amount->currency()->value),
                        'unit_amount' => $request->amount->amount(),
                        'product_data' => [
                            'name' => $productName,
                        ],
                    ],
                    'quantity' => 1,
                ],
            ],
            'client_reference_id' => $request->reference,
            'metadata' => $this->metadata($request),
        ];

        $email = $request->customer?->email;

        if (is_string($email) && trim($email) !== '') {
            $payload['customer_email'] = trim($email);
        }

        try {
            $response = $this->http()
                ->withToken($this->secretKey())
                ->asForm()
                ->post($this->baseUrl.'/checkout/sessions', $payload);
        } catch (Throwable $exception) {
            throw InitiationFailedException::dueTo($this->name(), 'Could not reach Stripe.', $exception);
        }

        $data = $response->json();

        if (! $response->successful()) {
            throw InitiationFailedException::dueTo(
                $this->name(),
                $this->describeError(is_array($data) ? $data : [], $response->status()),
            );
        }

        if (
            ! is_array($data)
            || ! isset($data['id'], $data['url'])
            || ! is_string($data['id'])
            || ! is_string($data['url'])
            || trim($data['id']) === ''
            || trim($data['url']) === ''
        ) {
            throw InitiationFailedException::dueTo(
                $this->name(),
                'Stripe returned an invalid Checkout Session response.',
            );
        }

        return Initiation::redirect($data['url'], $request->reference, $data['id']);
    }

    public function verify(Request $request, ?Money $amount = null): PaymentResult
    {
        $sessionId = $request->query('session_id');

        if (! is_string($sessionId) || trim($sessionId) === '') {
            $routeSessionId = $request->route('session_id');

            if (is_string($routeSessionId) && trim($routeSessionId) !== '') {
                $sessionId = $routeSessionId;
            }
        }

        if (! is_string($sessionId) || trim($sessionId) === '') {
            throw InvalidCallbackException::because('Missing Stripe Checkout session_id.');
        }

        return $this->retrieveSession(trim($sessionId));
    }

    public function lookup(string $id, ?Money $amount = null): PaymentResult
    {
        if (trim($id) === '') {
            throw InvalidPaymentRequestException::forField('id', 'Stripe lookup requires a Checkout Session id.');
        }

        return $this->retrieveSession(trim($id));
    }

    public function refund(string $transactionId, RefundRequest $request): RefundResult
    {
        if (trim($transactionId) === '') {
            throw InvalidPaymentRequestException::forField(
                'transactionId',
                'Stripe refund requires the PaymentIntent id from a completed payment.',
            );
        }

        if ($request->mobile !== null && trim($request->mobile) !== '') {
            throw InvalidPaymentRequestException::forField(
                'mobile',
                'Stripe refunds do not support mobile numbers.',
            );
        }

        try {
            $response = $this->http()
                ->withToken($this->secretKey())
                ->asForm()
                ->post($this->baseUrl.'/refunds', [
                    'payment_intent' => $transactionId,
                    'amount' => $request->amount->amount(),
                ]);
        } catch (Throwable $exception) {
            throw RefundFailedException::dueTo($this->name(), 'Could not reach the Stripe refund API.', $exception);
        }

        $decoded = $response->json();
        $data = is_array($decoded) ? $decoded : [];
        $raw = is_array($decoded) ? $decoded : ['status' => $response->status()];
        $providerStatus = is_string($data['status'] ?? null) ? trim($data['status']) : '';

        if ($response->successful() && strtolower($providerStatus) === 'succeeded') {
            $amount = $this->moneyFromStripe($data['amount'] ?? null, $data['currency'] ?? null);

            return new RefundResult(
                status: RefundStatus::Completed,
                amount: $amount ?? $request->amount,
                transactionId: $transactionId,
                gatewayStatus: $providerStatus,
                raw: $data,
            );
        }

        $failureReason = $this->errorMessage($data);

        if ($failureReason === null) {
            $failureReason = $providerStatus !== ''
                ? 'refund_'.strtolower($providerStatus)
                : 'refund_http_'.$response->status();
        }

        return new RefundResult(
            status: RefundStatus::Failed,
            amount: $request->amount,
            raw: $raw,
            failureReason: $failureReason,
        );
    }

    /**
     * @return list<Currency>
     */
    protected function supportedCurrencies(): array
    {
        return Currency::cases();
    }

    private function retrieveSession(string $sessionId): PaymentResult
    {
        try {
            $response = $this->http()
                ->withToken($this->secretKey())
                ->get($this->baseUrl.'/checkout/sessions/'.rawurlencode($sessionId));
        } catch (Throwable $exception) {
            throw VerificationTransportException::forGateway(
                $this->name(),
                'Stripe Checkout Session lookup request failed.',
                $exception,
            );
        }

        $data = $response->json();

        if ($response->status() === 404) {
            return new PaymentResult(
                status: PaymentStatus::Failed,
                gatewayStatus: 'not_found',
                raw: is_array($data) ? $data : [],
                failureReason: 'not_found',
            );
        }

        if (! $response->successful() || ! is_array($data)) {
            throw VerificationTransportException::forGateway(
                $this->name(),
                'Stripe Checkout Session lookup returned HTTP '.$response->status().'.',
            );
        }

        return $this->resultFromSession($data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resultFromSession(array $data): PaymentResult
    {
        $paymentStatusRaw = $data['payment_status'] ?? null;
        $sessionStatusRaw = $data['status'] ?? null;
        $paymentStatus = is_string($paymentStatusRaw) ? strtolower(trim($paymentStatusRaw)) : '';
        $sessionStatus = is_string($sessionStatusRaw) ? strtolower(trim($sessionStatusRaw)) : '';

        $status = match (true) {
            in_array($paymentStatus, ['paid', 'no_payment_required'], true) => PaymentStatus::Paid,
            $sessionStatus === 'expired' => PaymentStatus::Expired,
            $sessionStatus === 'open' => PaymentStatus::Pending,
            default => PaymentStatus::Ambiguous,
        };

        $failureReason = match ($status) {
            PaymentStatus::Expired => 'expired',
            PaymentStatus::Ambiguous => $sessionStatus === 'complete' && $paymentStatus === 'unpaid'
                ? 'unpaid'
                : ($paymentStatus === '' && $sessionStatus === '' ? 'unexpected_response' : 'ambiguous_status'),
            default => null,
        };

        $reference = $this->stringOrNull($data['client_reference_id'] ?? null);

        if ($reference === null && is_array($data['metadata'] ?? null)) {
            $reference = $this->stringOrNull($data['metadata']['reference'] ?? null);
        }

        $gatewayStatus = is_string($paymentStatusRaw) && trim($paymentStatusRaw) !== ''
            ? $paymentStatusRaw
            : (is_string($sessionStatusRaw) && trim($sessionStatusRaw) !== '' ? $sessionStatusRaw : null);

        return new PaymentResult(
            status: $status,
            amount: $this->moneyFromStripe($data['amount_total'] ?? null, $data['currency'] ?? null),
            reference: $reference,
            transactionId: $this->paymentIntentId($data['payment_intent'] ?? null),
            gatewayStatus: $gatewayStatus,
            raw: $data,
            failureReason: $failureReason,
        );
    }

    /**
     * @return array<string, string>
     */
    private function metadata(PaymentRequest $request): array
    {
        $metadata = ['reference' => $request->reference];
        $option = $request->options['metadata'] ?? null;

        if ($option === null) {
            return $metadata;
        }

        if (! is_array($option)) {
            throw InvalidPaymentRequestException::forField('metadata', 'Must be an array of string keys and scalar values.');
        }

        foreach ($option as $key => $value) {
            if (! is_string($key) || trim($key) === '' || ! is_scalar($value)) {
                throw InvalidPaymentRequestException::forField('metadata', 'Keys must be non-empty strings and values must be scalar.');
            }

            $metadata[$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        return $metadata;
    }

    private function withSessionIdPlaceholder(string $url): string
    {
        if (str_contains($url, '{CHECKOUT_SESSION_ID}')) {
            return $url;
        }

        $fragment = '';

        if (($position = strpos($url, '#')) !== false) {
            $fragment = substr($url, $position);
            $url = substr($url, 0, $position);
        }

        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.'session_id={CHECKOUT_SESSION_ID}'.$fragment;
    }

    private function moneyFromStripe(mixed $amount, mixed $currency): ?Money
    {
        if (is_string($amount) && ctype_digit($amount)) {
            $amount = (int) $amount;
        }

        if (! is_int($amount) || $amount < 0) {
            return null;
        }

        $currencyCode = $this->stringOrNull($currency);

        if ($currencyCode === null) {
            return null;
        }

        $resolvedCurrency = Currency::tryFrom(strtoupper($currencyCode));

        if ($resolvedCurrency === null) {
            return null;
        }

        return Money::of($amount, $resolvedCurrency);
    }

    private function paymentIntentId(mixed $value): ?string
    {
        if (is_string($value) && trim($value) !== '') {
            return $value;
        }

        if (is_array($value)) {
            return $this->stringOrNull($value['id'] ?? null);
        }

        return null;
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private function secretKey(): string
    {
        return $this->config->requireString('secret_key');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function describeError(array $data, int $status): string
    {
        return 'Stripe rejected the request: '.($this->errorMessage($data) ?? 'HTTP '.$status);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function errorMessage(array $data): ?string
    {
        $error = $data['error'] ?? null;
        $message = is_array($error) && is_string($error['message'] ?? null)
            ? $error['message']
            : (is_string($data['message'] ?? null) ? $data['message'] : null);

        if ($message === null || trim($message) === '') {
            return null;
        }

        $message = trim($message);
        $secret = $this->config->string('secret_key');

        if ($secret !== null && $secret !== '') {
            $message = str_replace($secret, '[REDACTED]', $message);
        }

        return mb_substr($message, 0, 300);
    }
}

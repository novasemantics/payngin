<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Drivers\Khalti;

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
use Novasemantics\Payngin\Exceptions\DriverNotConfiguredException;
use Novasemantics\Payngin\Exceptions\InitiationFailedException;
use Novasemantics\Payngin\Exceptions\InvalidCallbackException;
use Novasemantics\Payngin\Exceptions\InvalidPaymentRequestException;
use Novasemantics\Payngin\Exceptions\RefundFailedException;
use Novasemantics\Payngin\Exceptions\VerificationTransportException;
use Novasemantics\Payngin\Money\Money;
use Novasemantics\Payngin\Support\DriverConfig;
use Throwable;

final class KhaltiDriver extends AbstractDriver implements SupportsRefunds
{
    private const SANDBOX_BASE_URL = 'https://dev.khalti.com/api/v2';

    private const LIVE_BASE_URL = 'https://khalti.com/api/v2';

    private readonly string $environment;

    public function __construct(DriverConfig $config)
    {
        parent::__construct($config);

        $this->config->requireString('secret_key');
        $this->config->requireString('website_url');

        $environment = $this->config->string('environment', 'sandbox');

        if (! in_array($environment, ['sandbox', 'live'], true)) {
            throw new DriverNotConfiguredException($this->name(), ['payngin.drivers.khalti.environment']);
        }

        $this->environment = $environment;
    }

    public function createPayment(PaymentRequest $request): Initiation
    {
        $this->assertCurrency($request->amount);
        $this->assertAmountWithinBounds($request->amount);

        $returnUrl = $request->successUrl ?? $request->failureUrl;

        if ($returnUrl === null) {
            throw InvalidPaymentRequestException::forField(
                'returnUrl',
                'Khalti requires returnUrl (or successUrl).'
            );
        }

        $payload = [
            'return_url' => $returnUrl,
            'website_url' => $this->websiteUrl(),
            'amount' => $request->amount->amount(),
            'purchase_order_id' => $request->reference,
            'purchase_order_name' => $request->description ?? $request->reference,
        ];

        $customer = $request->customer?->toArray();

        if ($customer !== null && $customer !== []) {
            $payload['customer_info'] = $customer;
        }

        foreach (['amount_breakdown', 'product_details'] as $option) {
            $value = $request->options[$option] ?? null;

            if ($value === null) {
                continue;
            }

            if (! is_array($value)) {
                throw InvalidPaymentRequestException::forField($option, 'Must be an array.');
            }

            if ($value !== []) {
                $payload[$option] = $value;
            }
        }

        $merchantFields = $request->options['merchant_fields'] ?? null;

        if ($merchantFields !== null) {
            if (! is_array($merchantFields)) {
                throw InvalidPaymentRequestException::forField('merchant_fields', 'Must be an array.');
            }

            foreach ($merchantFields as $key => $value) {
                if (! is_string($key) || ! str_starts_with($key, 'merchant_') || ! is_scalar($value)) {
                    throw InvalidPaymentRequestException::forField(
                        'merchant_fields',
                        'Keys must start with "merchant_" and values must be scalar.'
                    );
                }

                $payload[$key] = $value;
            }
        }

        try {
            $response = $this->http()
                ->withToken($this->secretKey(), 'Key')
                ->post($this->baseUrl().'/epayment/initiate/', $payload);
        } catch (Throwable $exception) {
            throw InitiationFailedException::dueTo($this->name(), 'Could not reach Khalti.', $exception);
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
            || ! isset($data['pidx'], $data['payment_url'])
            || ! is_string($data['pidx'])
            || ! is_string($data['payment_url'])
            || $data['pidx'] === ''
            || $data['payment_url'] === ''
        ) {
            throw InitiationFailedException::dueTo(
                $this->name(),
                'Khalti returned an invalid initiation response.',
            );
        }

        return Initiation::redirect($data['payment_url'], $request->reference, $data['pidx']);
    }

    public function verify(Request $request, ?Money $amount = null): PaymentResult
    {
        $pidx = $request->query('pidx');

        if (! is_string($pidx) || $pidx === '') {
            throw InvalidCallbackException::because('Missing Khalti pidx.');
        }

        $purchaseOrderId = $request->query('purchase_order_id');
        $reference = is_string($purchaseOrderId) && $purchaseOrderId !== '' ? $purchaseOrderId : null;

        return $this->lookupByPidx($pidx, $reference);
    }

    public function lookup(string $id, ?Money $amount = null): PaymentResult
    {
        return $this->lookupByPidx($id, null);
    }

    public function refund(string $transactionId, RefundRequest $request): RefundResult
    {
        $url = $this->refundBaseUrl().'/api/merchant-transaction/'.rawurlencode($transactionId).'/refund/';

        $payload = [
            'amount' => $request->amount->amount(),
        ];

        if ($request->mobile !== null) {
            $payload['mobile'] = $request->mobile;
        }

        try {
            $response = $this->http()
                ->withToken($this->secretKey(), 'Key')
                ->post($url, $payload);
        } catch (Throwable $exception) {
            throw RefundFailedException::dueTo($this->name(), 'Could not reach the Khalti refund API.', $exception);
        }

        $data = $response->json();
        $raw = is_array($data) ? $data : ['status' => $response->status()];

        if ($response->successful()) {
            $detail = is_array($data) ? ($data['detail'] ?? null) : null;

            if (is_string($detail) && str_contains(strtolower($detail), 'success')) {
                return new RefundResult(
                    status: RefundStatus::Completed,
                    amount: $request->amount,
                    transactionId: $transactionId,
                    gatewayStatus: $detail,
                    raw: $raw,
                );
            }
        }

        $detail = is_array($data) ? ($data['detail'] ?? null) : null;
        $failureReason = is_string($detail) && $detail !== ''
            ? $detail
            : 'refund_http_'.$response->status();

        return new RefundResult(
            status: RefundStatus::Failed,
            amount: $request->amount,
            raw: $raw,
            failureReason: $failureReason,
        );
    }

    protected function minAmount(): Money
    {
        return Money::npr(max(0, $this->config->int('min_amount_minor_units', 1000)));
    }

    private function baseUrl(): string
    {
        return rtrim(
            $this->config->string('base_url')
                ?? ($this->environment === 'live' ? self::LIVE_BASE_URL : self::SANDBOX_BASE_URL),
            '/',
        );
    }

    private function refundBaseUrl(): string
    {
        $configured = $this->config->string('refund_base_url');

        if ($configured !== null) {
            return rtrim($configured, '/');
        }

        $parts = parse_url($this->baseUrl());
        $scheme = is_array($parts) && isset($parts['scheme']) ? $parts['scheme'] : 'https';
        $host = is_array($parts) && isset($parts['host']) ? $parts['host'] : 'khalti.com';
        $port = is_array($parts) && isset($parts['port']) ? ':'.$parts['port'] : '';

        return $scheme.'://'.$host.$port;
    }

    private function secretKey(): string
    {
        return $this->config->requireString('secret_key');
    }

    private function websiteUrl(): string
    {
        return $this->config->requireString('website_url');
    }

    private function lookupByPidx(string $pidx, ?string $reference): PaymentResult
    {
        try {
            $response = $this->http()
                ->withToken($this->secretKey(), 'Key')
                ->post($this->baseUrl().'/epayment/lookup/', ['pidx' => $pidx]);
        } catch (Throwable $exception) {
            throw VerificationTransportException::forGateway($this->name(), 'Khalti lookup request failed.', $exception);
        }

        $data = $response->json();

        if ($response->status() === 404) {
            return new PaymentResult(
                status: PaymentStatus::Failed,
                reference: $reference,
                transactionId: null,
                gatewayStatus: 'not_found',
                raw: is_array($data) ? $data : [],
                failureReason: 'not_found',
            );
        }

        if (! in_array($response->status(), [200, 400], true) || ! is_array($data)) {
            throw VerificationTransportException::forGateway(
                $this->name(),
                'Khalti lookup returned HTTP '.$response->status().'.'
            );
        }

        /** @var array<string, mixed> $data */
        $rawStatus = $data['status'] ?? null;

        if (! is_string($rawStatus) || trim($rawStatus) === '') {
            return new PaymentResult(
                status: PaymentStatus::Ambiguous,
                reference: $reference,
                raw: $data,
                failureReason: 'unexpected_response',
            );
        }

        $responsePidx = $data['pidx'] ?? null;

        if (is_string($responsePidx) && $responsePidx !== '' && ! hash_equals($pidx, $responsePidx)) {
            return new PaymentResult(
                status: PaymentStatus::Ambiguous,
                reference: $reference,
                gatewayStatus: $rawStatus,
                raw: $data,
                failureReason: 'pidx_mismatch',
            );
        }

        $status = match (strtolower(trim($rawStatus))) {
            'completed' => ($data['refunded'] ?? false) === true ? PaymentStatus::Refunded : PaymentStatus::Paid,
            'pending', 'initiated' => PaymentStatus::Pending,
            'expired' => PaymentStatus::Expired,
            'user canceled', 'user cancelled' => PaymentStatus::Canceled,
            'refunded' => PaymentStatus::Refunded,
            'partially refunded' => PaymentStatus::PartiallyRefunded,
            default => PaymentStatus::Ambiguous,
        };

        $amount = null;
        $totalAmount = $data['total_amount'] ?? null;

        if (is_int($totalAmount) || (is_string($totalAmount) && is_numeric($totalAmount))) {
            $amount = Money::npr((int) $totalAmount);
        }

        $transactionId = $data['transaction_id'] ?? null;

        $failureReason = match ($status) {
            PaymentStatus::Expired => 'expired',
            PaymentStatus::Canceled => 'canceled',
            PaymentStatus::Ambiguous => 'ambiguous_status',
            default => null,
        };

        return new PaymentResult(
            status: $status,
            amount: $amount,
            reference: $reference,
            transactionId: is_string($transactionId) && $transactionId !== '' ? $transactionId : null,
            gatewayStatus: $rawStatus,
            raw: $data,
            failureReason: $failureReason,
        );
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function describeError(array $data, int $status): string
    {
        $messages = [];

        foreach ($data as $key => $value) {
            if ($key === 'error_key') {
                continue;
            }

            $this->collectErrorMessages($value, $messages);
        }

        $fallback = isset($data['error_key']) && is_string($data['error_key']) && $data['error_key'] !== ''
            ? $data['error_key']
            : 'HTTP '.$status;

        $summary = $messages !== [] ? implode(' ', $messages) : $fallback;

        $secret = $this->config->string('secret_key');

        if ($secret !== null && $secret !== '') {
            $summary = str_replace($secret, '[REDACTED]', $summary);
        }

        return 'Khalti rejected the request: '.mb_substr($summary, 0, 300);
    }

    /**
     * @param  list<string>  $messages
     */
    private function collectErrorMessages(mixed $value, array &$messages): void
    {
        if (is_string($value) && $value !== '') {
            $messages[] = $value;

            return;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                $this->collectErrorMessages($item, $messages);
            }
        }
    }
}

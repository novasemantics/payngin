<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Drivers\Esewa;

use Illuminate\Http\Request;
use InvalidArgumentException;
use JsonException;
use Novasemantics\Payngin\Data\Initiation;
use Novasemantics\Payngin\Data\PaymentRequest;
use Novasemantics\Payngin\Data\PaymentResult;
use Novasemantics\Payngin\Drivers\AbstractDriver;
use Novasemantics\Payngin\Enums\PaymentStatus;
use Novasemantics\Payngin\Exceptions\DriverNotConfiguredException;
use Novasemantics\Payngin\Exceptions\InvalidCallbackException;
use Novasemantics\Payngin\Exceptions\InvalidPaymentRequestException;
use Novasemantics\Payngin\Exceptions\InvalidSignatureException;
use Novasemantics\Payngin\Exceptions\VerificationTransportException;
use Novasemantics\Payngin\Money\Currency;
use Novasemantics\Payngin\Money\Money;
use Novasemantics\Payngin\Support\AmountParser;
use Novasemantics\Payngin\Support\DriverConfig;
use Throwable;

final class EsewaDriver extends AbstractDriver
{
    private const SANDBOX_FORM_URL = 'https://rc-epay.esewa.com.np/api/epay/main/v2/form';

    private const LIVE_FORM_URL = 'https://epay.esewa.com.np/api/epay/main/v2/form';

    private const SANDBOX_STATUS_URL = 'https://rc.esewa.com.np/api/epay/transaction/status/';

    private const LIVE_STATUS_URL = 'https://epay.esewa.com.np/api/epay/transaction/status/';

    private readonly string $environment;

    private readonly EsewaSigner $signer;

    public function __construct(DriverConfig $config)
    {
        parent::__construct($config);

        $this->config->requireString('product_code');
        $this->config->requireString('secret_key');

        $environment = $this->config->string('environment', 'sandbox');

        if (! in_array($environment, ['sandbox', 'live'], true)) {
            throw new DriverNotConfiguredException($this->name(), ['payngin.drivers.esewa.environment']);
        }

        $this->environment = $environment;
        $this->signer = new EsewaSigner;
    }

    public function createPayment(PaymentRequest $request): Initiation
    {
        $this->assertCurrency($request->amount);
        $this->assertAmountWithinBounds($request->amount);

        if (preg_match('/^[A-Za-z0-9-]+$/', $request->reference) !== 1) {
            throw InvalidPaymentRequestException::forField(
                'reference',
                'eSewa reference may contain only letters, numbers and hyphens.'
            );
        }

        if ($request->successUrl === null) {
            throw InvalidPaymentRequestException::forField('successUrl', 'eSewa requires a successUrl.');
        }

        if ($request->failureUrl === null) {
            throw InvalidPaymentRequestException::forField('failureUrl', 'eSewa requires a failureUrl.');
        }

        $total = $request->amount->toDecimalString();
        $productCode = $this->productCode();
        $signedFieldNames = 'total_amount,transaction_uuid,product_code';

        $fields = [
            'amount' => $total,
            'tax_amount' => '0',
            'product_service_charge' => '0',
            'product_delivery_charge' => '0',
            'total_amount' => $total,
            'transaction_uuid' => $request->reference,
            'product_code' => $productCode,
            'success_url' => $request->successUrl,
            'failure_url' => $request->failureUrl,
            'signed_field_names' => $signedFieldNames,
            'signature' => $this->signer->signRequest(
                $total,
                $request->reference,
                $productCode,
                $this->secretKey(),
            ),
        ];

        foreach ($this->properties($request) as $key => $value) {
            $fields['properties['.$key.']'] = $value;
        }

        return Initiation::formPost($this->formUrl(), $fields, $request->reference);
    }

    public function verify(Request $request, ?Money $amount = null): PaymentResult
    {
        $raw = $request->query('data');

        if (! is_string($raw) || $raw === '') {
            throw InvalidCallbackException::because(
                'Missing eSewa callback data. eSewa failure returns carry no data; call lookup() with your reference and amount.'
            );
        }

        $decoded = base64_decode($raw, true);

        if ($decoded === false) {
            throw InvalidCallbackException::because('Malformed eSewa callback payload.');
        }

        try {
            $data = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw InvalidCallbackException::because('Malformed eSewa callback payload.');
        }

        if (! is_array($data)) {
            throw InvalidCallbackException::because('Malformed eSewa callback payload.');
        }

        /** @var array<string, mixed> $data */
        if (! $this->signer->verifyResponse($data, $this->secretKey())) {
            throw InvalidSignatureException::forGateway($this->name());
        }

        $productCode = $data['product_code'] ?? null;

        if (! is_string($productCode) || ! hash_equals($this->productCode(), $productCode)) {
            throw InvalidCallbackException::because('Product code mismatch.');
        }

        $transactionUuid = $data['transaction_uuid'] ?? null;

        if (! is_string($transactionUuid) || $transactionUuid === '') {
            throw InvalidCallbackException::because('Missing transaction_uuid.');
        }

        $callbackAmount = $this->parseProviderMoney($data['total_amount'] ?? null, Currency::NPR);

        if ($callbackAmount === null) {
            throw InvalidCallbackException::because('Invalid callback amount.');
        }

        // Use the canonical amount string (same format createPayment sends); provider
        // callbacks may format amounts like "1,000.0".
        $requestedTotal = $amount !== null ? $amount->toDecimalString() : $callbackAmount->toDecimalString();
        $statusData = $this->requestStatus($transactionUuid, $requestedTotal);

        $result = $this->resultFromStatus($statusData);

        $transactionId = $this->stringOrNull(
            $statusData['ref_id'] ?? $statusData['refId'] ?? null
        );

        return new PaymentResult(
            status: $result->status,
            amount: $callbackAmount,
            reference: $transactionUuid,
            transactionId: $transactionId,
            gatewayStatus: $result->gatewayStatus,
            raw: ['callback' => $data, 'status' => $statusData],
            failureReason: $result->failureReason,
        );
    }

    public function lookup(string $id, ?Money $amount = null): PaymentResult
    {
        if ($amount === null) {
            throw InvalidPaymentRequestException::forField(
                'amount',
                'eSewa lookup requires the payment amount.'
            );
        }

        $statusData = $this->requestStatus($id, $amount->toDecimalString());
        $result = $this->resultFromStatus($statusData);

        $providerAmount = $this->parseProviderMoney(
            $statusData['total_amount'] ?? $statusData['totalAmount'] ?? null,
            Currency::NPR,
        );

        $transactionId = $this->stringOrNull(
            $statusData['ref_id'] ?? $statusData['refId'] ?? null
        );

        return new PaymentResult(
            status: $result->status,
            amount: $providerAmount,
            reference: $id,
            transactionId: $transactionId,
            gatewayStatus: $result->gatewayStatus,
            raw: $statusData,
            failureReason: $result->failureReason,
        );
    }

    /**
     * @return array<string, string>
     */
    private function properties(PaymentRequest $request): array
    {
        $properties = $request->options['properties'] ?? null;

        if ($properties === null) {
            return [];
        }

        if (! is_array($properties)) {
            throw InvalidPaymentRequestException::forField('properties', 'Must be an array of up to 3 fields.');
        }

        if (count($properties) > 3) {
            throw InvalidPaymentRequestException::forField('properties', 'eSewa supports at most 3 property fields.');
        }

        $normalized = [];

        foreach ($properties as $key => $value) {
            if (! is_string($key) || $key === '' || ! is_scalar($value)) {
                throw InvalidPaymentRequestException::forField(
                    'properties',
                    'Keys must be non-empty strings and values must be scalar.'
                );
            }

            $normalized[$key] = (string) $value;
        }

        return $normalized;
    }

    private function formUrl(): string
    {
        return $this->config->string('form_url')
            ?? ($this->environment === 'live' ? self::LIVE_FORM_URL : self::SANDBOX_FORM_URL);
    }

    private function statusUrl(): string
    {
        return $this->config->string('status_url')
            ?? ($this->environment === 'live' ? self::LIVE_STATUS_URL : self::SANDBOX_STATUS_URL);
    }

    private function productCode(): string
    {
        return $this->config->requireString('product_code');
    }

    private function secretKey(): string
    {
        return $this->config->requireString('secret_key');
    }

    /**
     * @return array<string, mixed>
     */
    private function requestStatus(string $transactionUuid, string $totalAmount): array
    {
        try {
            $response = $this->http()->get($this->statusUrl(), [
                'product_code' => $this->productCode(),
                'total_amount' => $totalAmount,
                'transaction_uuid' => $transactionUuid,
            ]);
        } catch (Throwable $exception) {
            throw VerificationTransportException::forGateway($this->name(), 'eSewa status API request failed.', $exception);
        }

        if (! $response->successful()) {
            throw VerificationTransportException::forGateway(
                $this->name(),
                'eSewa status API returned HTTP '.$response->status().'.'
            );
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw VerificationTransportException::forGateway($this->name(), 'eSewa status API returned an invalid response.');
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resultFromStatus(array $data): PaymentResult
    {
        $rawStatus = $data['status'] ?? null;

        if (! is_string($rawStatus) || trim($rawStatus) === '') {
            $errorMessage = $data['error_message'] ?? null;
            $code = $data['code'] ?? null;

            if ($code === 0 || is_string($errorMessage)) {
                return new PaymentResult(
                    status: PaymentStatus::Ambiguous,
                    gatewayStatus: is_string($rawStatus) && $rawStatus !== '' ? $rawStatus : null,
                    raw: $data,
                    failureReason: 'service_unavailable',
                );
            }

            return new PaymentResult(
                status: PaymentStatus::Ambiguous,
                raw: $data,
                failureReason: 'unexpected_response',
            );
        }

        $normalized = strtoupper(trim($rawStatus));

        $status = match ($normalized) {
            'COMPLETE' => PaymentStatus::Paid,
            'PENDING' => PaymentStatus::Pending,
            'AMBIGUOUS' => PaymentStatus::Ambiguous,
            'NOT_FOUND' => PaymentStatus::Failed,
            'CANCELED' => PaymentStatus::Canceled,
            'FULL_REFUND' => PaymentStatus::Refunded,
            'PARTIAL_REFUND' => PaymentStatus::PartiallyRefunded,
            default => PaymentStatus::Ambiguous,
        };

        $failureReason = match ($status) {
            PaymentStatus::Failed => 'not_found',
            PaymentStatus::Canceled => 'canceled',
            PaymentStatus::Ambiguous => 'ambiguous_status',
            default => null,
        };

        return new PaymentResult(
            status: $status,
            gatewayStatus: $rawStatus,
            raw: $data,
            failureReason: $failureReason,
        );
    }

    private function parseProviderMoney(mixed $value, Currency $currency): ?Money
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        // eSewa docs show formatted amounts such as "1,000.0" in responses.
        $normalized = str_replace(',', '', trim($value));

        try {
            return AmountParser::toMoney($normalized, $currency);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function stringOrNull(mixed $value): ?string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }

        if (is_int($value) && $value !== 0) {
            return (string) $value;
        }

        return null;
    }
}

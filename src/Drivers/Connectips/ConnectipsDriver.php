<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Drivers\Connectips;

use Illuminate\Http\Request;
use Novasemantics\Payngin\Data\Initiation;
use Novasemantics\Payngin\Data\PaymentRequest;
use Novasemantics\Payngin\Data\PaymentResult;
use Novasemantics\Payngin\Drivers\AbstractDriver;
use Novasemantics\Payngin\Enums\PaymentStatus;
use Novasemantics\Payngin\Exceptions\DriverNotConfiguredException;
use Novasemantics\Payngin\Exceptions\InitiationFailedException;
use Novasemantics\Payngin\Exceptions\InvalidCallbackException;
use Novasemantics\Payngin\Exceptions\InvalidPaymentRequestException;
use Novasemantics\Payngin\Exceptions\VerificationTransportException;
use Novasemantics\Payngin\Money\Money;
use Novasemantics\Payngin\Support\DriverConfig;
use Throwable;

final class ConnectipsDriver extends AbstractDriver
{
    private const SANDBOX_BASE_URL = 'https://uat.connectips.com';

    private const LOGIN_PATH = '/connectipswebgw/loginpage';

    private const VALIDATE_PATH = '/connectipswebws/api/creditor/validatetxn';

    private readonly string $baseUrl;

    private readonly string $merchantId;

    private readonly string $appId;

    private readonly string $appName;

    private readonly ConnectipsSigner $signer;

    public function __construct(DriverConfig $config)
    {
        parent::__construct($config);

        $environment = $config->string('environment', 'sandbox');

        if (! in_array($environment, ['sandbox', 'live'], true)) {
            throw new DriverNotConfiguredException('connectips', ['payngin.drivers.connectips.environment']);
        }

        $baseUrl = $config->string('base_url');

        if ($baseUrl === null) {
            if ($environment === 'live') {
                throw new DriverNotConfiguredException('connectips', ['payngin.drivers.connectips.base_url']);
            }

            $baseUrl = self::SANDBOX_BASE_URL;
        }

        $merchantId = $config->requireString('merchant_id');

        if (! ctype_digit($merchantId) || strlen($merchantId) > 20) {
            throw new DriverNotConfiguredException('connectips', ['payngin.drivers.connectips.merchant_id']);
        }

        $appId = $config->requireString('app_id');

        if (strlen($appId) > 15) {
            throw new DriverNotConfiguredException('connectips', ['payngin.drivers.connectips.app_id']);
        }

        $appName = $config->requireString('app_name');

        if (strlen($appName) > 30) {
            throw new DriverNotConfiguredException('connectips', ['payngin.drivers.connectips.app_name']);
        }

        $config->requireString('password');

        if (! $config->has('private_key_path')) {
            $config->requireString('certificate_path');
            $config->requireString('certificate_password');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $this->merchantId = $merchantId;
        $this->appId = $appId;
        $this->appName = $appName;
        $this->signer = new ConnectipsSigner;
    }

    public function createPayment(PaymentRequest $request): Initiation
    {
        $this->assertCurrency($request->amount);
        $this->assertAmountWithinBounds($request->amount);

        $referenceLength = mb_strlen($request->reference);

        if ($referenceLength < 1 || $referenceLength > 20) {
            throw InvalidPaymentRequestException::forField(
                'reference',
                'ConnectIPS reference must be between 1 and 20 characters.'
            );
        }

        $remarks = $this->remarks($request);
        $particulars = $this->particulars($request, $remarks);
        $amount = (string) $request->amount->amount();

        $fields = [
            'MERCHANTID' => $this->merchantId,
            'APPID' => $this->appId,
            'APPNAME' => $this->appName,
            'TXNID' => $request->reference,
            'TXNDATE' => $this->nowInNepal()->format('d-m-Y'),
            'TXNCRNCY' => 'NPR',
            'TXNAMT' => $amount,
            'REFERENCEID' => $request->reference,
            'REMARKS' => $remarks,
            'PARTICULARS' => $particulars,
        ];

        $message = $this->signer->initiationMessage($fields);

        try {
            $token = $this->signer->sign(
                $message,
                $this->config->string('certificate_path'),
                $this->config->string('certificate_password'),
                $this->config->string('private_key_path'),
            );
        } catch (Throwable $exception) {
            throw InitiationFailedException::dueTo(
                $this->name(),
                'Could not sign the ConnectIPS request.',
                $exception,
            );
        }

        $fields['TOKEN'] = $token;

        return Initiation::formPost($this->baseUrl.self::LOGIN_PATH, $fields, $request->reference);
    }

    public function verify(Request $request, ?Money $amount = null): PaymentResult
    {
        $txnId = $request->query('TXNID');

        if (! is_string($txnId) || $txnId === '') {
            throw InvalidCallbackException::because('Missing ConnectIPS TXNID.');
        }

        if ($amount === null) {
            throw InvalidPaymentRequestException::because('ConnectIPS verification requires the payment amount.');
        }

        return $this->validatetxn($txnId, $amount);
    }

    public function lookup(string $id, ?Money $amount = null): PaymentResult
    {
        if ($amount === null) {
            throw InvalidPaymentRequestException::because('ConnectIPS verification requires the payment amount.');
        }

        return $this->validatetxn($id, $amount);
    }

    private function remarks(PaymentRequest $request): string
    {
        $remarks = $request->options['remarks'] ?? null;

        if ($remarks !== null && ! is_string($remarks)) {
            throw InvalidPaymentRequestException::forField('remarks', 'Must be a string.');
        }

        if (! is_string($remarks) || $remarks === '') {
            $remarks = $request->description ?? $request->reference;
        }

        return $this->ensureMaxLength($remarks, 50, 'remarks');
    }

    private function particulars(PaymentRequest $request, string $remarks): string
    {
        $particulars = $request->options['particulars'] ?? null;

        if ($particulars !== null && ! is_string($particulars)) {
            throw InvalidPaymentRequestException::forField('particulars', 'Must be a string.');
        }

        if (! is_string($particulars) || $particulars === '') {
            $particulars = $remarks;
        }

        return $this->ensureMaxLength($particulars, 100, 'particulars');
    }

    private function validatetxn(string $txnId, Money $amount): PaymentResult
    {
        $amountString = (string) $amount->amount();
        $message = $this->signer->validationMessage(
            $this->merchantId,
            $this->appId,
            $txnId,
            $amountString,
        );

        try {
            $token = $this->signer->sign(
                $message,
                $this->config->string('certificate_path'),
                $this->config->string('certificate_password'),
                $this->config->string('private_key_path'),
            );
        } catch (Throwable $exception) {
            throw VerificationTransportException::forGateway(
                $this->name(),
                'Could not sign the ConnectIPS validation request.',
                $exception,
            );
        }

        $body = [
            'merchantId' => (int) $this->merchantId,
            'appId' => $this->appId,
            'referenceId' => $txnId,
            'txnAmt' => $amount->amount(),
            'token' => $token,
        ];

        try {
            $response = $this->http()
                ->withBasicAuth($this->appId, $this->config->requireString('password'))
                ->post($this->baseUrl.self::VALIDATE_PATH, $body);
        } catch (Throwable $exception) {
            throw VerificationTransportException::forGateway($this->name(), 'ConnectIPS validation request failed.', $exception);
        }

        if ($response->status() !== 200) {
            throw VerificationTransportException::forGateway(
                $this->name(),
                'ConnectIPS validation returned HTTP '.$response->status().'.'
            );
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw VerificationTransportException::forGateway($this->name(), 'ConnectIPS validation returned an invalid response.');
        }

        /** @var array<string, mixed> $data */
        return $this->resultFromValidationResponse($txnId, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resultFromValidationResponse(string $txnId, array $data): PaymentResult
    {
        $referenceId = $data['referenceId'] ?? null;

        if (is_string($referenceId) && $referenceId !== '' && ! hash_equals($txnId, $referenceId)) {
            return new PaymentResult(
                status: PaymentStatus::Ambiguous,
                reference: $txnId,
                raw: $data,
                failureReason: 'reference_mismatch',
            );
        }

        $rawStatus = $data['status'] ?? null;

        if (! is_string($rawStatus) || trim($rawStatus) === '') {
            return new PaymentResult(
                status: PaymentStatus::Ambiguous,
                reference: $txnId,
                raw: $data,
                failureReason: 'unexpected_response',
            );
        }

        $normalized = strtoupper(trim($rawStatus));

        $status = match ($normalized) {
            'SUCCESS' => PaymentStatus::Paid,
            'FAILED', 'ERROR' => PaymentStatus::Failed,
            'PENDING', 'INITIATED', 'PROCESSING' => PaymentStatus::Pending,
            default => PaymentStatus::Ambiguous,
        };

        $txnAmt = $this->parseMinorUnits($data['txnAmt'] ?? null);
        $amount = $txnAmt !== null ? Money::npr($txnAmt) : null;

        $failureReason = match ($status) {
            PaymentStatus::Failed => strtolower($normalized),
            PaymentStatus::Ambiguous => 'ambiguous_status',
            default => null,
        };

        return new PaymentResult(
            status: $status,
            amount: $amount,
            reference: $txnId,
            transactionId: null,
            gatewayStatus: $rawStatus,
            raw: $data,
            failureReason: $failureReason,
        );
    }

    private function parseMinorUnits(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }

        if (is_float($value)) {
            $value = (string) $value;
        }

        if (! is_string($value)) {
            return null;
        }

        if (preg_match('/^(\d+)(?:\.0+)?$/', trim($value), $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }
}

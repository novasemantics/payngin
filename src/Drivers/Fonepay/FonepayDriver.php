<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Drivers\Fonepay;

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
use SimpleXMLElement;
use Throwable;

final class FonepayDriver extends AbstractDriver
{
    private const SANDBOX_CLIENT_API = 'https://dev-clientapi.fonepay.com';

    private const LIVE_CLIENT_API = 'https://clientapi.fonepay.com';

    private const SANDBOX_MERCHANT_API = 'https://dev-merchantapi.fonepay.com';

    private const LIVE_MERCHANT_API = 'https://merchantapi.fonepay.com';

    private const TXN_VERIFICATION_PATH = '/api/merchant/merchantDetailsForThirdParty/txnVerification';

    private const LEGACY_VERIFICATION_PATH = '/api/merchantRequest/verificationMerchant';

    private readonly string $environment;

    private readonly string $verificationMode;

    private readonly FonepaySigner $signer;

    public function __construct(DriverConfig $config)
    {
        parent::__construct($config);

        $this->config->requireString('merchant_code');
        $this->config->requireString('secret_key');

        $environment = $this->config->string('environment', 'sandbox');

        if (! in_array($environment, ['sandbox', 'live'], true)) {
            throw new DriverNotConfiguredException($this->name(), ['payngin.drivers.fonepay.environment']);
        }

        $mode = $this->config->string('verification_mode', 'auto');

        if (! in_array($mode, ['auto', 'txn_verification', 'legacy'], true)) {
            throw new DriverNotConfiguredException($this->name(), ['payngin.drivers.fonepay.verification_mode']);
        }

        if ($mode === 'txn_verification') {
            $this->config->requireString('username');
            $this->config->requireString('password');
        }

        $this->environment = $environment;
        $this->verificationMode = $mode;
        $this->signer = new FonepaySigner;
    }

    public function createPayment(PaymentRequest $request): Initiation
    {
        $this->assertCurrency($request->amount);
        $this->assertAmountWithinBounds($request->amount);

        $returnUrl = $request->successUrl ?? $request->failureUrl;

        if ($returnUrl === null) {
            throw InvalidPaymentRequestException::forField(
                'returnUrl',
                'Fonepay requires returnUrl (or successUrl).'
            );
        }

        $referenceLength = mb_strlen($request->reference);

        if ($referenceLength < 3 || $referenceLength > 25) {
            throw InvalidPaymentRequestException::forField(
                'reference',
                'Fonepay reference must be between 3 and 25 characters.'
            );
        }

        $remarks1 = $this->ensureMaxLength(
            $request->description ?? $request->reference,
            160,
            'description'
        );
        $remarks2 = $this->remarks2($request);
        $amount = $this->formatAmount($request->amount);
        $date = $this->nowInNepal()->format('m/d/Y');
        $merchantCode = $this->merchantCode();

        $params = [
            'PID' => $merchantCode,
            'MD' => 'P',
            'PRN' => $request->reference,
            'AMT' => $amount,
            'CRN' => 'NPR',
            'DT' => $date,
            'R1' => $remarks1,
            'R2' => $remarks2,
            'RU' => $returnUrl,
        ];

        $params['DV'] = $this->signer->requestDv(
            $merchantCode,
            $request->reference,
            $amount,
            'NPR',
            $date,
            $remarks1,
            $remarks2,
            $returnUrl,
            $this->secretKey(),
        );

        $url = $this->clientApiBaseUrl().'/api/merchantRequest?'.http_build_query($params);

        return Initiation::redirect($url, $request->reference);
    }

    public function verify(Request $request, ?Money $amount = null): PaymentResult
    {
        $params = $this->callbackParams($request);

        if ($params['PRN'] === '') {
            throw InvalidCallbackException::because('Missing Fonepay PRN.');
        }

        if ($params['PID'] === '' || ! hash_equals($this->merchantCode(), $params['PID'])) {
            throw InvalidCallbackException::because('Merchant code mismatch.');
        }

        if ($params['DV'] === '') {
            throw InvalidSignatureException::forGateway($this->name());
        }

        $expectedDv = $this->signer->responseDv(
            $params['PRN'],
            $params['PID'],
            $params['PS'],
            $params['RC'],
            $params['UID'],
            $params['BC'],
            $params['INI'],
            $params['P_AMT'],
            $params['R_AMT'],
            $this->secretKey(),
        );

        if (! hash_equals(strtoupper($expectedDv), strtoupper($params['DV']))) {
            throw InvalidSignatureException::forGateway($this->name());
        }

        if ($amount !== null) {
            $amountString = $this->formatAmount($amount);
        } else {
            if ($params['R_AMT'] === '') {
                throw InvalidCallbackException::because('Missing Fonepay callback amount.');
            }

            $amountString = $params['R_AMT'];
        }

        if ($this->usesTxnVerification()) {
            return $this->verifyWithTxnApi($params['PRN'], $amountString, $params['PRN']);
        }

        if ($params['UID'] === '' || $params['BC'] === '') {
            throw InvalidCallbackException::because('Missing legacy verification fields.');
        }

        return $this->verifyWithLegacyApi($params, $amountString);
    }

    public function lookup(string $id, ?Money $amount = null): PaymentResult
    {
        if ($amount === null) {
            throw InvalidPaymentRequestException::because('Fonepay lookup requires the payment amount.');
        }

        if (! $this->usesTxnVerification()) {
            throw InvalidPaymentRequestException::because(
                'Fonepay lookup requires txnVerification credentials (username and password).'
            );
        }

        return $this->verifyWithTxnApi($id, $this->formatAmount($amount), $id);
    }

    /**
     * @return array{PRN: string, PID: string, PS: string, RC: string, UID: string, BC: string, INI: string, P_AMT: string, R_AMT: string, DV: string}
     */
    private function callbackParams(Request $request): array
    {
        return [
            'PRN' => $this->queryString($request, 'PRN'),
            'PID' => $this->queryString($request, 'PID'),
            'PS' => $this->queryString($request, 'PS'),
            'RC' => $this->queryString($request, 'RC'),
            'UID' => $this->queryString($request, 'UID'),
            'BC' => $this->queryString($request, 'BC'),
            'INI' => $this->queryString($request, 'INI'),
            'P_AMT' => $this->queryString($request, 'P_AMT'),
            'R_AMT' => $this->queryString($request, 'R_AMT'),
            'DV' => $this->queryString($request, 'DV'),
        ];
    }

    private function queryString(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : '';
    }

    private function remarks2(PaymentRequest $request): string
    {
        $remarks2 = $request->options['remarks2'] ?? null;

        if ($remarks2 !== null && ! is_string($remarks2)) {
            throw InvalidPaymentRequestException::forField('remarks2', 'Must be a string.');
        }

        $value = is_string($remarks2) && $remarks2 !== '' ? $remarks2 : 'N/A';

        return $this->ensureMaxLength($value, 50, 'remarks2');
    }

    private function formatAmount(Money $money): string
    {
        return $money->amount() % 100 === 0
            ? $money->toDecimalString(0)
            : $money->toDecimalString();
    }

    private function verifyWithTxnApi(string $prn, string $amount, string $reference): PaymentResult
    {
        $merchantCode = $this->merchantCode();
        $path = self::TXN_VERIFICATION_PATH;

        try {
            $jsonAmount = json_encode($amount, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $jsonPrn = json_encode($prn, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $jsonMerchant = json_encode($merchantCode, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw VerificationTransportException::forGateway($this->name(), 'Could not encode Fonepay verification payload.', $exception);
        }

        $body = '{"prn": '.$jsonPrn.',"merchantCode": '.$jsonMerchant.',"amount": '.$jsonAmount.'}';
        $username = $this->config->requireString('username');
        $password = $this->config->requireString('password');
        $auth = $this->signer->txnVerificationAuth($username, $password, $path, $body, $this->secretKey());

        try {
            $response = $this->http()
                ->withHeaders([
                    'Authorization' => 'Basic '.base64_encode($username.':'.$password),
                    'auth' => $auth,
                ])
                ->withBody($body, 'application/json')
                ->send('POST', $this->merchantApiBaseUrl().$path);
        } catch (Throwable $exception) {
            throw VerificationTransportException::forGateway($this->name(), 'Fonepay verification request failed.', $exception);
        }

        if ($response->status() !== 200) {
            throw VerificationTransportException::forGateway(
                $this->name(),
                'Fonepay verification returned HTTP '.$response->status().'.'
            );
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw VerificationTransportException::forGateway($this->name(), 'Fonepay verification returned an invalid response.');
        }

        /** @var array<string, mixed> $data */
        return $this->resultFromTxnResponse($data, $reference);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resultFromTxnResponse(array $data, string $reference): PaymentResult
    {
        $rawStatus = $data['paymentStatus'] ?? null;

        $status = match (is_string($rawStatus) ? strtolower(trim($rawStatus)) : '') {
            'success' => PaymentStatus::Paid,
            'pending' => PaymentStatus::Pending,
            'failed' => PaymentStatus::Failed,
            default => PaymentStatus::Ambiguous,
        };

        $failureReason = match ($status) {
            PaymentStatus::Failed => 'failed',
            PaymentStatus::Ambiguous => 'ambiguous_status',
            default => null,
        };

        $amountValue = $data['totalTransactionAmount'] ?? $data['requestedAmount'] ?? null;
        $providerAmount = $this->parseProviderMoney($amountValue);
        $trace = $this->stringOrNull($data['fonepayTraceId'] ?? null);

        return new PaymentResult(
            status: $status,
            amount: $providerAmount,
            reference: $reference,
            transactionId: $trace,
            gatewayStatus: is_string($rawStatus) && trim($rawStatus) !== '' ? $rawStatus : null,
            raw: $data,
            failureReason: $failureReason,
        );
    }

    /**
     * @param  array{PRN: string, PID: string, PS: string, RC: string, UID: string, BC: string, INI: string, P_AMT: string, R_AMT: string, DV: string}  $params
     */
    private function verifyWithLegacyApi(array $params, string $amountString): PaymentResult
    {
        $uid = $params['UID'];
        $bid = $params['BC'];

        if ($uid === '' || $bid === '') {
            throw InvalidCallbackException::because('Missing legacy verification fields.');
        }

        $merchantCode = $this->merchantCode();
        $prn = $params['PRN'];
        $dv = $this->signer->legacyVerificationDv(
            $merchantCode,
            $amountString,
            $prn,
            $bid,
            $uid,
            $this->secretKey(),
        );

        try {
            $response = $this->http()->get($this->clientApiBaseUrl().self::LEGACY_VERIFICATION_PATH, [
                'PRN' => $prn,
                'PID' => $merchantCode,
                'BID' => $bid,
                'AMT' => $amountString,
                'UID' => $uid,
                'DV' => $dv,
            ]);
        } catch (Throwable $exception) {
            throw VerificationTransportException::forGateway($this->name(), 'Fonepay legacy verification request failed.', $exception);
        }

        if ($response->status() !== 200) {
            throw VerificationTransportException::forGateway(
                $this->name(),
                'Fonepay legacy verification returned HTTP '.$response->status().'.'
            );
        }

        $xml = $response->body();

        if (stripos($xml, '<!doctype') !== false || stripos($xml, '<!entity') !== false) {
            throw VerificationTransportException::forGateway($this->name(), 'Unsafe Fonepay verification response.');
        }

        $previous = libxml_use_internal_errors(true);
        $parsed = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($parsed === false) {
            throw VerificationTransportException::forGateway($this->name(), 'Invalid Fonepay verification response.');
        }

        $successNode = $parsed->success ?? null;
        $responseCodeNode = $parsed->response_code ?? null;

        if ($successNode === null || $responseCodeNode === null) {
            throw VerificationTransportException::forGateway($this->name(), 'Incomplete Fonepay verification response.');
        }

        $success = strtolower(trim((string) $successNode)) === 'true';
        $responseCode = strtolower(trim((string) $responseCodeNode));
        $uniqueIdNode = $parsed->uniqueId ?? null;
        $uniqueId = $uniqueIdNode !== null ? $this->stringOrNull(trim((string) $uniqueIdNode)) : null;

        $encoded = json_decode((string) json_encode($parsed), true);
        $raw = is_array($encoded) ? $encoded : [];

        $transactionId = $uniqueId ?? $uid;
        $gatewayStatus = $responseCode !== '' ? $responseCode : null;

        if ($success && $responseCode === 'successful') {
            $amountNode = $parsed->amount ?? null;
            $providerAmount = $amountNode !== null
                ? $this->parseProviderMoney((string) $amountNode)
                : null;

            return new PaymentResult(
                status: PaymentStatus::Paid,
                amount: $providerAmount,
                reference: $prn,
                transactionId: $transactionId,
                gatewayStatus: $gatewayStatus,
                raw: $raw,
            );
        }

        if (! $success || in_array($responseCode, ['failed', 'cancel', 'cancelled'], true)) {
            return new PaymentResult(
                status: PaymentStatus::Failed,
                reference: $prn,
                transactionId: $transactionId,
                gatewayStatus: $gatewayStatus,
                raw: $raw,
                failureReason: $responseCode !== '' ? $responseCode : 'failed',
            );
        }

        return new PaymentResult(
            status: PaymentStatus::Ambiguous,
            reference: $prn,
            transactionId: $transactionId,
            gatewayStatus: $gatewayStatus,
            raw: $raw,
            failureReason: 'ambiguous_status',
        );
    }

    private function usesTxnVerification(): bool
    {
        if ($this->verificationMode === 'txn_verification') {
            return true;
        }

        if ($this->verificationMode === 'legacy') {
            return false;
        }

        return $this->config->has('username') && $this->config->has('password');
    }

    private function parseProviderMoney(mixed $value): ?Money
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return AmountParser::toMoney($value, Currency::NPR);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function stringOrNull(mixed $value): ?string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return null;
    }

    private function merchantCode(): string
    {
        return $this->config->requireString('merchant_code');
    }

    private function secretKey(): string
    {
        return $this->config->requireString('secret_key');
    }

    private function clientApiBaseUrl(): string
    {
        return rtrim(
            $this->config->string('client_api_base_url')
                ?? ($this->environment === 'live' ? self::LIVE_CLIENT_API : self::SANDBOX_CLIENT_API),
            '/',
        );
    }

    private function merchantApiBaseUrl(): string
    {
        return rtrim(
            $this->config->string('merchant_api_base_url')
                ?? ($this->environment === 'live' ? self::LIVE_MERCHANT_API : self::SANDBOX_MERCHANT_API),
            '/',
        );
    }
}

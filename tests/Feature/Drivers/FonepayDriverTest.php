<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Novasemantics\Payngin\Data\PaymentRequest;
use Novasemantics\Payngin\Drivers\Fonepay\FonepayDriver;
use Novasemantics\Payngin\Drivers\Fonepay\FonepaySigner;
use Novasemantics\Payngin\Enums\InitiationType;
use Novasemantics\Payngin\Enums\PaymentStatus;
use Novasemantics\Payngin\Exceptions\DriverNotConfiguredException;
use Novasemantics\Payngin\Exceptions\InvalidCallbackException;
use Novasemantics\Payngin\Exceptions\InvalidPaymentRequestException;
use Novasemantics\Payngin\Exceptions\InvalidSignatureException;
use Novasemantics\Payngin\Exceptions\VerificationTransportException;
use Novasemantics\Payngin\Money\Money;
use Novasemantics\Payngin\Support\Capability;
use Novasemantics\Payngin\Support\DriverConfig;

const FONEPAY_TEST_MERCHANT = 'MERCHANT1';

const FONEPAY_TEST_SECRET = 'fonepay-secret';

const FONEPAY_TXN_PATH = '/api/merchant/merchantDetailsForThirdParty/txnVerification';

const FONEPAY_TXN_URL = 'https://dev-merchantapi.fonepay.com'.FONEPAY_TXN_PATH;

const FONEPAY_LEGACY_URL = 'https://dev-clientapi.fonepay.com/api/merchantRequest/verificationMerchant';

function fonepayTestDriver(array $config = []): FonepayDriver
{
    return new FonepayDriver(new DriverConfig('fonepay', array_merge([
        'environment' => 'sandbox',
        'merchant_code' => FONEPAY_TEST_MERCHANT,
        'secret_key' => FONEPAY_TEST_SECRET,
        'username' => 'user@example.com',
        'password' => 'pass123',
        'verification_mode' => 'txn_verification',
    ], $config)));
}

/**
 * @param  array<string, string>  $overrides
 * @return array<string, string>
 */
function fonepayTestParams(array $overrides = [], string $secret = FONEPAY_TEST_SECRET): array
{
    $params = array_merge([
        'PRN' => 'PRN123456789',
        'PID' => FONEPAY_TEST_MERCHANT,
        'PS' => 'true',
        'RC' => 'successful',
        'UID' => 'UID123',
        'BC' => 'NICENPKA',
        'INI' => '9800000000',
        'P_AMT' => '1500.50',
        'R_AMT' => '1500.50',
    ], $overrides);

    $params['DV'] = (new FonepaySigner)->responseDv(
        $params['PRN'],
        $params['PID'],
        $params['PS'],
        $params['RC'],
        $params['UID'],
        $params['BC'],
        $params['INI'],
        $params['P_AMT'],
        $params['R_AMT'],
        $secret,
    );

    return $params;
}

it('reproduces official Fonepay signature vectors', function (): void {
    $signer = new FonepaySigner;
    $secret = 'a7e3512f5032480a83137793cb2021dc';

    expect($signer->responseDv(
        'd1580724437729',
        'NBQM',
        'true',
        'successful',
        '36463',
        'NICENPKA',
        '9841845631',
        '20.0',
        '30',
        $secret,
    ))->toBe('667860224021DF1891F7DE873A37B1DEDA720CCDC43F63BC88F86ED20F579E0DE66526D37C71B1D14A8D466E4B740D17D4FF274CD2819FD6ED2AA3D9A89D7C52')
        ->and($signer->txnVerificationAuth(
            'gnw71090@zwoho.com',
            'Fonepay@12345',
            '/merchant/merchantDetailsForThirdParty/txnVerification',
            '{"prn": "d1549791827186","merchantCode": "NBQM","amount": "30"}',
            $secret,
        ))->toBe('0d3ebe65246182596de0d417e8e39d37ebe2f5da028c52ae0a33a05062a3bded8a737c3ff82b6f1a6d9442d11cfcb0432d86998af81f481948c0af7b346f4fa2');

    $requestDv = $signer->requestDv(
        'MERCHANT1',
        'PRN123',
        '1500.50',
        'NPR',
        '12/21/2026',
        'Order',
        'N/A',
        'https://shop.test/cb',
        FONEPAY_TEST_SECRET,
    );

    $expectedRequest = strtoupper(hash_hmac(
        'sha512',
        'MERCHANT1,P,PRN123,1500.50,NPR,12/21/2026,Order,N/A,https://shop.test/cb',
        FONEPAY_TEST_SECRET,
    ));

    expect($requestDv)->toBe($expectedRequest)
        ->and($signer->requestDv('MERCHANT1', 'PRN123', '1500.50', 'NPR', '12/21/2026', 'Order', 'N/A', 'https://shop.test/other', FONEPAY_TEST_SECRET))->not->toBe($expectedRequest)
        ->and($signer->legacyVerificationDv('MERCHANT1', '1500.50', 'PRN123', 'NICENPKA', 'UID123', FONEPAY_TEST_SECRET))
        ->toBe(strtoupper(hash_hmac('sha512', 'MERCHANT1,1500.50,PRN123,NICENPKA,UID123', FONEPAY_TEST_SECRET)));
});

it('builds a signed Fonepay redirect URL using Nepal dates, remarks, and amount formatting', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-20 19:00:00', 'UTC'));

    try {
        $driver = fonepayTestDriver();

        $initiation = $driver->createPayment(
            PaymentRequest::make(Money::npr(150050), 'order-fp')
                ->description('Order #1')
                ->returnUrl('https://shop.test/return')
                ->option('remarks2', 'Table 4')
        );
    } finally {
        CarbonImmutable::setTestNow();
    }

    $url = (string) $initiation->url;
    $query = [];
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    $expectedDv = (new FonepaySigner)->requestDv(
        FONEPAY_TEST_MERCHANT,
        'order-fp',
        '1500.50',
        'NPR',
        '12/21/2026',
        'Order #1',
        'Table 4',
        'https://shop.test/return',
        FONEPAY_TEST_SECRET,
    );

    expect($initiation->type)->toBe(InitiationType::Redirect)
        ->and($initiation->reference)->toBe('order-fp')
        ->and($initiation->gatewayReference)->toBeNull()
        ->and(parse_url($url, PHP_URL_SCHEME))->toBe('https')
        ->and(parse_url($url, PHP_URL_HOST))->toBe('dev-clientapi.fonepay.com')
        ->and(parse_url($url, PHP_URL_PATH))->toBe('/api/merchantRequest')
        ->and($query)->toBe([
            'PID' => FONEPAY_TEST_MERCHANT,
            'MD' => 'P',
            'PRN' => 'order-fp',
            'AMT' => '1500.50',
            'CRN' => 'NPR',
            'DT' => '12/21/2026',
            'R1' => 'Order #1',
            'R2' => 'Table 4',
            'RU' => 'https://shop.test/return',
            'DV' => $expectedDv,
        ]);
});

it('trims whole rupee amounts and defaults remarks for Fonepay', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-20 19:00:00', 'UTC'));

    try {
        $driver = fonepayTestDriver();

        $initiation = $driver->createPayment(
            PaymentRequest::make(Money::npr(150000), 'order-whole')
                ->failureUrl('https://shop.test/failure')
        );
    } finally {
        CarbonImmutable::setTestNow();
    }

    $query = [];
    parse_str((string) parse_url((string) $initiation->url, PHP_URL_QUERY), $query);

    expect($query['AMT'])->toBe('1500')
        ->and($query['R1'])->toBe('order-whole')
        ->and($query['R2'])->toBe('N/A')
        ->and($query['RU'])->toBe('https://shop.test/failure');
});

it('uses Fonepay live and overridden client URLs', function (): void {
    $live = fonepayTestDriver(['environment' => 'live']);
    $liveInitiation = $live->createPayment(
        PaymentRequest::make(Money::npr(1000), 'order-live')->returnUrl('https://shop.test/r')
    );

    $custom = fonepayTestDriver(['client_api_base_url' => 'https://proxy.test/client/']);
    $customInitiation = $custom->createPayment(
        PaymentRequest::make(Money::npr(1000), 'order-custom')->returnUrl('https://shop.test/r')
    );

    expect(parse_url((string) $liveInitiation->url, PHP_URL_HOST))->toBe('clientapi.fonepay.com')
        ->and(parse_url((string) $customInitiation->url, PHP_URL_HOST))->toBe('proxy.test')
        ->and(parse_url((string) $customInitiation->url, PHP_URL_PATH))->toBe('/client/api/merchantRequest');
});

it('validates Fonepay request fields, references, URLs, and options before any HTTP call', function (Closure $makeRequest): void {
    $driver = fonepayTestDriver();
    Http::fake();

    expect(fn () => $driver->createPayment($makeRequest()))
        ->toThrow(InvalidPaymentRequestException::class);

    Http::assertNothingSent();
})->with([
    'missing returnUrl' => [fn () => PaymentRequest::make(Money::npr(1000), 'order-1')],
    'reference too short' => [fn () => PaymentRequest::make(Money::npr(1000), 'ab')->returnUrl('https://shop.test/r')],
    'reference too long' => [fn () => PaymentRequest::make(Money::npr(1000), str_repeat('a', 26))->returnUrl('https://shop.test/r')],
    'description too long' => [fn () => PaymentRequest::make(Money::npr(1000), 'order-1')->description(str_repeat('a', 161))->returnUrl('https://shop.test/r')],
    'remarks2 too long' => [fn () => PaymentRequest::make(Money::npr(1000), 'order-1')->option('remarks2', str_repeat('b', 51))->returnUrl('https://shop.test/r')],
    'remarks2 not string' => [fn () => PaymentRequest::make(Money::npr(1000), 'order-1')->option('remarks2', ['x'])->returnUrl('https://shop.test/r')],
    'invalid returnUrl' => [fn () => PaymentRequest::make(Money::npr(1000), 'order-1')->returnUrl('ftp://shop.test/r')],
    'zero amount' => [fn () => PaymentRequest::make(Money::npr(0), 'order-1')->returnUrl('https://shop.test/r')],
]);

it('validates Fonepay configuration', function (): void {
    expect(fn () => fonepayTestDriver(['merchant_code' => '']))->toThrow(DriverNotConfiguredException::class)
        ->and(fn () => fonepayTestDriver(['secret_key' => '']))->toThrow(DriverNotConfiguredException::class)
        ->and(fn () => fonepayTestDriver(['environment' => 'staging']))->toThrow(DriverNotConfiguredException::class)
        ->and(fn () => fonepayTestDriver(['verification_mode' => 'magic']))->toThrow(DriverNotConfiguredException::class)
        ->and(fn () => fonepayTestDriver(['verification_mode' => 'txn_verification', 'username' => null]))->toThrow(DriverNotConfiguredException::class)
        ->and(fn () => fonepayTestDriver(['verification_mode' => 'txn_verification', 'password' => null]))->toThrow(DriverNotConfiguredException::class);

    $legacy = fonepayTestDriver(['verification_mode' => 'legacy', 'username' => null, 'password' => null]);
    expect($legacy->name())->toBe('fonepay');
});

it('verifies a Fonepay callback via txnVerification with exact body, basic auth, and HMAC auth header', function (): void {
    $driver = fonepayTestDriver();
    $params = fonepayTestParams();
    $response = [
        'fonepayTraceId' => 'TRACE1',
        'merchantCode' => FONEPAY_TEST_MERCHANT,
        'paymentStatus' => 'success',
        'prn' => 'PRN123456789',
        'requestedAmount' => '1500.50',
        'totalTransactionAmount' => '1500.50',
        'transactionDate' => '2026-12-20',
        'initiator' => '9800000000',
    ];

    Http::fake([FONEPAY_TXN_URL => Http::response($response)]);

    $result = $driver->verify(Request::create('/callback/fonepay', 'GET', $params));

    expect($result->status)->toBe(PaymentStatus::Paid)
        ->and($result->isPaid())->toBeTrue()
        ->and($result->amount)->toEqual(Money::npr(150050))
        ->and($result->reference)->toBe('PRN123456789')
        ->and($result->transactionId)->toBe('TRACE1')
        ->and($result->gatewayStatus)->toBe('success')
        ->and($result->failureReason)->toBeNull()
        ->and($result->raw)->toBe($response);

    $expectedBody = '{"prn": "PRN123456789","merchantCode": "MERCHANT1","amount": "1500.50"}';
    $expectedAuth = (new FonepaySigner)->txnVerificationAuth(
        'user@example.com',
        'pass123',
        FONEPAY_TXN_PATH,
        $expectedBody,
        FONEPAY_TEST_SECRET,
    );

    Http::assertSent(function (ClientRequest $request) use ($expectedBody, $expectedAuth): bool {
        return $request->url() === FONEPAY_TXN_URL
            && $request->method() === 'POST'
            && ($request->header('Authorization')[0] ?? null) === 'Basic '.base64_encode('user@example.com:pass123')
            && ($request->header('auth')[0] ?? null) === $expectedAuth
            && $request->body() === $expectedBody;
    });
});

it('uses the provided amount for the Fonepay txnVerification body when given', function (): void {
    $driver = fonepayTestDriver();
    $params = fonepayTestParams();

    Http::fake([FONEPAY_TXN_URL => Http::response([
        'fonepayTraceId' => 'TRACE2',
        'paymentStatus' => 'pending',
        'requestedAmount' => '1500.00',
    ])]);

    $result = $driver->verify(
        Request::create('/callback/fonepay', 'GET', $params),
        Money::npr(150000),
    );

    expect($result->status)->toBe(PaymentStatus::Pending)
        ->and($result->amount)->toEqual(Money::npr(150000));

    Http::assertSent(function (ClientRequest $request): bool {
        return $request->url() === FONEPAY_TXN_URL
            && $request->body() === '{"prn": "PRN123456789","merchantCode": "MERCHANT1","amount": "1500"}';
    });
});

it('requires a callback R_AMT when no amount is provided for Fonepay verification', function (): void {
    $driver = fonepayTestDriver();
    $params = fonepayTestParams(['R_AMT' => '']);
    Http::fake();

    expect(fn () => $driver->verify(Request::create('/callback/fonepay', 'GET', $params)))
        ->toThrow(InvalidCallbackException::class);

    Http::assertNothingSent();
});

it('uses the provided amount when the Fonepay callback R_AMT is empty', function (): void {
    $driver = fonepayTestDriver();
    $params = fonepayTestParams(['R_AMT' => '']);

    Http::fake([FONEPAY_TXN_URL => Http::response([
        'fonepayTraceId' => 'TRACE3',
        'paymentStatus' => 'success',
        'requestedAmount' => '1500.50',
    ])]);

    $result = $driver->verify(
        Request::create('/callback/fonepay', 'GET', $params),
        Money::npr(150050),
    );

    expect($result->status)->toBe(PaymentStatus::Paid)
        ->and($result->amount)->toEqual(Money::npr(150050));
});

it('rejects Fonepay callbacks with invalid signatures or identifiers before any HTTP call', function (string $case, string $exception): void {
    $driver = fonepayTestDriver();
    Http::fake();

    $params = match ($case) {
        'missing_prn' => fonepayTestParams(['PRN' => '']),
        'pid_mismatch' => fonepayTestParams(['PID' => 'OTHERMERCHANT']),
        'missing_dv' => (function (): array {
            $params = fonepayTestParams();
            unset($params['DV']);

            return $params;
        })(),
        'tampered_dv' => (function (): array {
            $params = fonepayTestParams();
            $params['DV'] = str_repeat('A', 128);

            return $params;
        })(),
        'tampered_amount' => (function (): array {
            $params = fonepayTestParams();
            $params['P_AMT'] = '1.00';

            return $params;
        })(),
        'tampered_uid' => (function (): array {
            $params = fonepayTestParams();
            $params['UID'] = 'OTHERUID';

            return $params;
        })(),
        default => fonepayTestParams(),
    };

    expect(fn () => $driver->verify(Request::create('/callback/fonepay', 'GET', $params)))
        ->toThrow($exception);

    Http::assertNothingSent();
})->with([
    'missing PRN' => ['missing_prn', InvalidCallbackException::class],
    'PID mismatch' => ['pid_mismatch', InvalidCallbackException::class],
    'missing DV' => ['missing_dv', InvalidSignatureException::class],
    'tampered DV' => ['tampered_dv', InvalidSignatureException::class],
    'tampered amount' => ['tampered_amount', InvalidSignatureException::class],
    'tampered UID' => ['tampered_uid', InvalidSignatureException::class],
]);

it('maps Fonepay txnVerification responses for lookups', function (array $response, PaymentStatus $expected, ?string $failureReason, ?Money $expectedAmount): void {
    $driver = fonepayTestDriver();
    Http::fake([FONEPAY_TXN_URL => Http::response($response)]);

    $result = $driver->lookup('PRN123456789', Money::npr(150050));

    expect($result->status)->toBe($expected)
        ->and($result->failureReason)->toBe($failureReason)
        ->and($result->reference)->toBe('PRN123456789')
        ->and($result->amount)->toEqual($expectedAmount);
})->with([
    'success' => [['fonepayTraceId' => 'T1', 'paymentStatus' => 'success', 'requestedAmount' => '1500.50', 'totalTransactionAmount' => '1500.50'], PaymentStatus::Paid, null, Money::npr(150050)],
    'pending' => [['fonepayTraceId' => 'T1', 'paymentStatus' => 'pending', 'requestedAmount' => '1500.50'], PaymentStatus::Pending, null, Money::npr(150050)],
    'failed' => [['fonepayTraceId' => 'T1', 'paymentStatus' => 'failed', 'requestedAmount' => '1500.50'], PaymentStatus::Failed, 'failed', Money::npr(150050)],
    'unknown status' => [['fonepayTraceId' => 'T1', 'paymentStatus' => 'weird', 'requestedAmount' => '1500.50'], PaymentStatus::Ambiguous, 'ambiguous_status', Money::npr(150050)],
    'missing status' => [['fonepayTraceId' => 'T1', 'requestedAmount' => '1500.50'], PaymentStatus::Ambiguous, 'ambiguous_status', Money::npr(150050)],
    'requested amount only' => [['fonepayTraceId' => 'T1', 'paymentStatus' => 'success', 'requestedAmount' => '1500.50', 'totalTransactionAmount' => null], PaymentStatus::Paid, null, Money::npr(150050)],
    'total amount preferred' => [['fonepayTraceId' => 'T1', 'paymentStatus' => 'success', 'requestedAmount' => '10.00', 'totalTransactionAmount' => '1500.50'], PaymentStatus::Paid, null, Money::npr(150050)],
    'missing amounts' => [['fonepayTraceId' => 'T1', 'paymentStatus' => 'success'], PaymentStatus::Paid, null, null],
    'invalid amount' => [['fonepayTraceId' => 'T1', 'paymentStatus' => 'success', 'requestedAmount' => 'nope'], PaymentStatus::Paid, null, null],
    'missing trace id' => [['paymentStatus' => 'success', 'requestedAmount' => '1500.50'], PaymentStatus::Paid, null, Money::npr(150050)],
]);

it('validates Fonepay lookup requirements before any HTTP call', function (): void {
    $driver = fonepayTestDriver();
    Http::fake();

    expect(fn () => $driver->lookup('PRN123456789'))
        ->toThrow(InvalidPaymentRequestException::class, 'Fonepay lookup requires the payment amount.');

    $legacy = fonepayTestDriver(['verification_mode' => 'legacy']);

    expect(fn () => $legacy->lookup('PRN123456789', Money::npr(150050)))
        ->toThrow(InvalidPaymentRequestException::class, 'Fonepay lookup requires txnVerification credentials (username and password).');

    $auto = fonepayTestDriver(['verification_mode' => 'auto', 'username' => null, 'password' => null]);

    expect(fn () => $auto->lookup('PRN123456789', Money::npr(150050)))
        ->toThrow(InvalidPaymentRequestException::class, 'Fonepay lookup requires txnVerification credentials (username and password).');

    Http::assertNothingSent();
});

it('looks up Fonepay status via txnVerification with the id and formatted amount', function (): void {
    $driver = fonepayTestDriver(['merchant_api_base_url' => 'https://proxy.test/merchant/']);
    Http::fake([
        'https://proxy.test/merchant'.FONEPAY_TXN_PATH => Http::response([
            'fonepayTraceId' => 'TRACE-LOOKUP',
            'paymentStatus' => 'success',
            'requestedAmount' => '1500',
            'totalTransactionAmount' => '1500.00',
        ]),
    ]);

    $result = $driver->lookup('PRN-LOOKUP-1', Money::npr(150000));

    expect($result->status)->toBe(PaymentStatus::Paid)
        ->and($result->reference)->toBe('PRN-LOOKUP-1')
        ->and($result->transactionId)->toBe('TRACE-LOOKUP')
        ->and($result->amount)->toEqual(Money::npr(150000));

    Http::assertSent(function (ClientRequest $request): bool {
        return $request->url() === 'https://proxy.test/merchant'.FONEPAY_TXN_PATH
            && $request->body() === '{"prn": "PRN-LOOKUP-1","merchantCode": "MERCHANT1","amount": "1500"}';
    });
});

it('raises VerificationTransportException for Fonepay txnVerification failures', function (Closure $fake): void {
    $driver = fonepayTestDriver();
    $fake();

    expect(fn () => $driver->lookup('PRN123456789', Money::npr(150050)))
        ->toThrow(VerificationTransportException::class);
})->with([
    'http 500' => [fn () => Http::fake(['*' => Http::response([], 500)])],
    'http 401' => [fn () => Http::fake(['*' => Http::response(['message' => 'cannot access this resource'], 401)])],
    'http 204' => [fn () => Http::fake(['*' => Http::response('', 204)])],
    'malformed body' => [fn () => Http::fake(['*' => Http::response('not-json', 200, ['Content-Type' => 'text/html'])])],
    'connection error' => [fn () => Http::fake(fn () => throw new ConnectionException('down'))],
]);

it('verifies Fonepay callbacks via legacy XML verification with a signed query', function (): void {
    $driver = fonepayTestDriver(['verification_mode' => 'legacy', 'username' => null, 'password' => null]);
    $params = fonepayTestParams();

    $xml = '<?xml version="1.0"?><response><success>true</success><response_code>successful</response_code><amount>1500.50</amount><uniqueId>UNIQ1</uniqueId></response>';
    Http::fake([FONEPAY_LEGACY_URL.'*' => Http::response($xml, 200, ['Content-Type' => 'application/xml'])]);

    $result = $driver->verify(Request::create('/callback/fonepay', 'GET', $params));

    expect($result->status)->toBe(PaymentStatus::Paid)
        ->and($result->amount)->toEqual(Money::npr(150050))
        ->and($result->reference)->toBe('PRN123456789')
        ->and($result->transactionId)->toBe('UNIQ1')
        ->and($result->gatewayStatus)->toBe('successful')
        ->and($result->failureReason)->toBeNull()
        ->and($result->raw)->toBeArray()
        ->and($result->raw['success'] ?? null)->not->toBeNull();

    $expectedDv = (new FonepaySigner)->legacyVerificationDv(
        FONEPAY_TEST_MERCHANT,
        '1500.50',
        'PRN123456789',
        'NICENPKA',
        'UID123',
        FONEPAY_TEST_SECRET,
    );

    Http::assertSent(function (ClientRequest $request) use ($expectedDv): bool {
        $query = [];
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return str_starts_with($request->url(), FONEPAY_LEGACY_URL)
            && $request->method() === 'GET'
            && ($query['PRN'] ?? null) === 'PRN123456789'
            && ($query['PID'] ?? null) === FONEPAY_TEST_MERCHANT
            && ($query['BID'] ?? null) === 'NICENPKA'
            && ($query['AMT'] ?? null) === '1500.50'
            && ($query['UID'] ?? null) === 'UID123'
            && ($query['DV'] ?? null) === $expectedDv;
    });
});

it('uses the provided amount for Fonepay legacy verification AMT and DV', function (): void {
    $driver = fonepayTestDriver(['verification_mode' => 'legacy']);
    $params = fonepayTestParams();

    $xml = '<?xml version="1.0"?><response><success>true</success><response_code>successful</response_code><amount>1500</amount><uniqueId>UNIQ-AMT</uniqueId></response>';
    Http::fake([FONEPAY_LEGACY_URL.'*' => Http::response($xml, 200)]);

    $result = $driver->verify(
        Request::create('/callback/fonepay', 'GET', $params),
        Money::npr(150000),
    );

    expect($result->status)->toBe(PaymentStatus::Paid)
        ->and($result->amount)->toEqual(Money::npr(150000));

    $expectedDv = (new FonepaySigner)->legacyVerificationDv(
        FONEPAY_TEST_MERCHANT,
        '1500',
        'PRN123456789',
        'NICENPKA',
        'UID123',
        FONEPAY_TEST_SECRET,
    );

    Http::assertSent(function (ClientRequest $request) use ($expectedDv): bool {
        $query = [];
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return ($query['AMT'] ?? null) === '1500'
            && ($query['DV'] ?? null) === $expectedDv;
    });
});

it('requires UID and BC for Fonepay legacy verification', function (array $overrides): void {
    $driver = fonepayTestDriver(['verification_mode' => 'legacy']);
    $params = fonepayTestParams($overrides);
    Http::fake();

    expect(fn () => $driver->verify(Request::create('/callback/fonepay', 'GET', $params)))
        ->toThrow(InvalidCallbackException::class);

    Http::assertNothingSent();
})->with([
    'missing UID' => [['UID' => '']],
    'missing BC' => [['BC' => '']],
]);

it('maps Fonepay legacy XML responses to unified statuses', function (string $xml, PaymentStatus $expected, ?string $failureReason, ?Money $expectedAmount, ?string $expectedTransactionId): void {
    $driver = fonepayTestDriver(['verification_mode' => 'legacy']);
    $params = fonepayTestParams();
    Http::fake(['*' => Http::response($xml, 200)]);

    $result = $driver->verify(Request::create('/callback/fonepay', 'GET', $params));

    expect($result->status)->toBe($expected)
        ->and($result->failureReason)->toBe($failureReason)
        ->and($result->amount)->toEqual($expectedAmount)
        ->and($result->reference)->toBe('PRN123456789')
        ->and($result->transactionId)->toBe($expectedTransactionId);
})->with([
    'successful' => ['<?xml version="1.0"?><response><success>true</success><response_code>successful</response_code><amount>1500.50</amount><uniqueId>UNIQ1</uniqueId></response>', PaymentStatus::Paid, null, Money::npr(150050), 'UNIQ1'],
    'successful missing amount' => ['<response><success>true</success><response_code>successful</response_code><uniqueId>UNIQ1</uniqueId></response>', PaymentStatus::Paid, null, null, 'UNIQ1'],
    'successful missing uniqueId' => ['<response><success>true</success><response_code>successful</response_code><amount>1500.50</amount></response>', PaymentStatus::Paid, null, Money::npr(150050), 'UID123'],
    'failed' => ['<response><success>false</success><response_code>failed</response_code><uniqueId>UNIQ2</uniqueId></response>', PaymentStatus::Failed, 'failed', null, 'UNIQ2'],
    'cancel' => ['<response><success>false</success><response_code>cancel</response_code></response>', PaymentStatus::Failed, 'cancel', null, 'UID123'],
    'cancelled' => ['<response><success>false</success><response_code>cancelled</response_code></response>', PaymentStatus::Failed, 'cancelled', null, 'UID123'],
    'failed empty response code' => ['<response><success>false</success><response_code></response_code></response>', PaymentStatus::Failed, 'failed', null, 'UID123'],
    'unexpected code' => ['<response><success>true</success><response_code>pending</response_code></response>', PaymentStatus::Ambiguous, 'ambiguous_status', null, 'UID123'],
]);

it('rejects malformed, incomplete, unsafe, or failed Fonepay legacy XML responses', function (Closure $fake): void {
    $driver = fonepayTestDriver(['verification_mode' => 'legacy']);
    $params = fonepayTestParams();
    $fake();

    expect(fn () => $driver->verify(Request::create('/callback/fonepay', 'GET', $params)))
        ->toThrow(VerificationTransportException::class);
})->with([
    'malformed xml' => [fn () => Http::fake(['*' => Http::response('<response><success>true', 200)])],
    'missing success node' => [fn () => Http::fake(['*' => Http::response('<response><response_code>successful</response_code></response>', 200)])],
    'missing response code node' => [fn () => Http::fake(['*' => Http::response('<response><success>true</success></response>', 200)])],
    'doctype xxe' => [fn () => Http::fake(['*' => Http::response('<!DOCTYPE response [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><response><success>true</success><response_code>successful</response_code><amount>&xxe;</amount></response>', 200)])],
    'entity declaration' => [fn () => Http::fake(['*' => Http::response('<!ENTITY xxe SYSTEM "file:///etc/passwd">', 200)])],
    'http 500' => [fn () => Http::fake(['*' => Http::response('', 500)])],
    'http 401' => [fn () => Http::fake(['*' => Http::response('', 401)])],
    'empty body' => [fn () => Http::fake(['*' => Http::response('', 200)])],
    'connection error' => [fn () => Http::fake(fn () => throw new ConnectionException('down'))],
]);

it('selects legacy verification in auto mode when credentials are missing', function (): void {
    $params = fonepayTestParams();
    $xml = '<response><success>true</success><response_code>successful</response_code><amount>1500.50</amount><uniqueId>UNIQ-AUTO</uniqueId></response>';

    Http::fake([FONEPAY_LEGACY_URL.'*' => Http::response($xml, 200)]);
    $autoLegacy = fonepayTestDriver(['verification_mode' => 'auto', 'username' => null, 'password' => null]);
    $legacyResult = $autoLegacy->verify(Request::create('/callback/fonepay', 'GET', $params));

    expect($legacyResult->status)->toBe(PaymentStatus::Paid)
        ->and($legacyResult->transactionId)->toBe('UNIQ-AUTO');

    Http::assertSent(fn (ClientRequest $request): bool => str_starts_with($request->url(), FONEPAY_LEGACY_URL));
    Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'txnVerification'));
});

it('selects txnVerification in auto mode when credentials are present', function (): void {
    $params = fonepayTestParams();

    Http::fake([FONEPAY_TXN_URL => Http::response([
        'fonepayTraceId' => 'TRACE-AUTO',
        'paymentStatus' => 'success',
        'requestedAmount' => '1500.50',
    ])]);

    $autoTxn = fonepayTestDriver(['verification_mode' => 'auto']);
    $txnResult = $autoTxn->verify(Request::create('/callback/fonepay', 'GET', $params));

    expect($txnResult->status)->toBe(PaymentStatus::Paid)
        ->and($txnResult->transactionId)->toBe('TRACE-AUTO');

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === FONEPAY_TXN_URL);
    Http::assertNotSent(fn (ClientRequest $request): bool => str_starts_with($request->url(), FONEPAY_LEGACY_URL));
});

it('declares Fonepay capabilities', function (): void {
    $driver = fonepayTestDriver();
    $capabilities = $driver->capabilities();

    expect($capabilities->refunds)->toBeFalse()
        ->and($capabilities->partialRefunds)->toBeFalse()
        ->and($capabilities->statusLookup)->toBeTrue()
        ->and($capabilities->toArray())->toBe([
            'refunds' => false,
            'partial_refunds' => false,
            'status_lookup' => true,
        ])
        ->and($driver->supports(Capability::REFUNDS))->toBeFalse()
        ->and($driver->supports(Capability::PARTIAL_REFUNDS))->toBeFalse()
        ->and($driver->supports(Capability::STATUS_LOOKUP))->toBeTrue()
        ->and($driver->supports('unknown'))->toBeFalse();
});

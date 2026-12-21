<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Novasemantics\Payngin\Data\PaymentRequest;
use Novasemantics\Payngin\Drivers\Connectips\ConnectipsDriver;
use Novasemantics\Payngin\Drivers\Connectips\ConnectipsSigner;
use Novasemantics\Payngin\Drivers\Connectips\ConnectipsSignerException;
use Novasemantics\Payngin\Enums\InitiationType;
use Novasemantics\Payngin\Enums\PaymentStatus;
use Novasemantics\Payngin\Exceptions\DriverNotConfiguredException;
use Novasemantics\Payngin\Exceptions\InitiationFailedException;
use Novasemantics\Payngin\Exceptions\InvalidCallbackException;
use Novasemantics\Payngin\Exceptions\InvalidPaymentRequestException;
use Novasemantics\Payngin\Exceptions\VerificationTransportException;
use Novasemantics\Payngin\Money\Money;
use Novasemantics\Payngin\Support\Capability;
use Novasemantics\Payngin\Support\DriverConfig;

const CONNECTIPS_VALIDATE_URL = 'https://uat.connectips.com/connectipswebws/api/creditor/validatetxn';

function connectipsTestFixtureDir(): string
{
    return dirname(__DIR__, 2).'/Fixtures/connectips';
}

function connectipsTestDriver(array $overrides = []): ConnectipsDriver
{
    return new ConnectipsDriver(new DriverConfig('connectips', array_merge([
        'environment' => 'sandbox',
        'base_url' => 'https://uat.connectips.com',
        'merchant_id' => '550',
        'app_id' => 'MER-550-APP-1',
        'app_name' => 'Test Merchant',
        'password' => 'api-password',
        'certificate_path' => connectipsTestFixtureDir().'/test-creditor.pfx',
        'certificate_password' => 'test-password',
    ], $overrides)));
}

function connectipsTestValidationResponse(string $referenceId, array $overrides = []): array
{
    return array_merge([
        'merchantId' => 550,
        'appId' => 'MER-550-APP-1',
        'referenceId' => $referenceId,
        'txnAmt' => '150050',
        'token' => null,
        'status' => 'SUCCESS',
        'statusDesc' => 'TRANSACTION SUCCESSFUL',
    ], $overrides);
}

function connectipsTestFakeValidation(string $txnId, array $overrides = [], int $httpStatus = 200): void
{
    Http::fake([
        CONNECTIPS_VALIDATE_URL => Http::response(connectipsTestValidationResponse($txnId, $overrides), $httpStatus),
    ]);
}

function connectipsTestVerifySignature(string $message, string $signatureBase64): bool
{
    $certificate = (string) file_get_contents(connectipsTestFixtureDir().'/test-cert.pem');
    $key = openssl_pkey_get_public($certificate);
    $signature = base64_decode($signatureBase64, true);

    if ($key === false || $signature === false) {
        return false;
    }

    return openssl_verify($message, $signature, $key, OPENSSL_ALGO_SHA256) === 1;
}

function connectipsTestInitiationMessage(array $fields): string
{
    return (new ConnectipsSigner)->initiationMessage([
        'MERCHANTID' => $fields['MERCHANTID'],
        'APPID' => $fields['APPID'],
        'APPNAME' => $fields['APPNAME'],
        'TXNID' => $fields['TXNID'],
        'TXNDATE' => $fields['TXNDATE'],
        'TXNCRNCY' => $fields['TXNCRNCY'],
        'TXNAMT' => $fields['TXNAMT'],
        'REFERENCEID' => $fields['REFERENCEID'],
        'REMARKS' => $fields['REMARKS'],
        'PARTICULARS' => $fields['PARTICULARS'],
    ]);
}

it('signs with the PFX fixture and PEM key, producing verifiable RSA-SHA256 signatures', function (): void {
    $signer = new ConnectipsSigner;
    $message = 'hello-connectips';

    $fromPfx = $signer->sign(
        $message,
        connectipsTestFixtureDir().'/test-creditor.pfx',
        'test-password',
        null,
    );

    $fromPem = $signer->sign(
        $message,
        null,
        null,
        connectipsTestFixtureDir().'/test-key.pem',
    );

    expect(connectipsTestVerifySignature($message, $fromPfx))->toBeTrue()
        ->and(connectipsTestVerifySignature($message, $fromPem))->toBeTrue()
        ->and($fromPfx)->toBe($fromPem)
        ->and(connectipsTestVerifySignature($message.'x', $fromPfx))->toBeFalse();

    expect(fn () => $signer->sign($message, connectipsTestFixtureDir().'/test-creditor.pfx', 'wrong-password', null))
        ->toThrow(ConnectipsSignerException::class, 'private_key_path')
        ->and(fn () => $signer->sign($message, connectipsTestFixtureDir().'/missing.pfx', 'test-password', null))
        ->toThrow(ConnectipsSignerException::class)
        ->and(fn () => $signer->sign($message, connectipsTestFixtureDir().'/test-cert.pem', 'test-password', null))
        ->toThrow(ConnectipsSignerException::class)
        ->and(fn () => $signer->sign($message, connectipsTestFixtureDir().'/test-cert.pem', null, null))
        ->toThrow(ConnectipsSignerException::class)
        ->and(fn () => $signer->sign($message, null, null, null))
        ->toThrow(ConnectipsSignerException::class);
});

it('builds exact ConnectIPS signing messages', function (): void {
    $signer = new ConnectipsSigner;

    $message = $signer->initiationMessage([
        'MERCHANTID' => '550',
        'APPID' => 'MER-550-APP-1',
        'APPNAME' => 'Test',
        'TXNID' => 'txn123',
        'TXNDATE' => '15-03-2022',
        'TXNCRNCY' => 'NPR',
        'TXNAMT' => '500',
        'REFERENCEID' => 'REF-001',
        'REMARKS' => 'RMKS-001',
        'PARTICULARS' => 'PART-001',
    ]);

    expect($message)->toBe('MERCHANTID=550,APPID=MER-550-APP-1,APPNAME=Test,TXNID=txn123,TXNDATE=15-03-2022,TXNCRNCY=NPR,TXNAMT=500,REFERENCEID=REF-001,REMARKS=RMKS-001,PARTICULARS=PART-001,TOKEN=TOKEN')
        ->and($signer->validationMessage('550', 'MER-550-APP-1', 'txn-123', '500'))
        ->toBe('MERCHANTID=550,APPID=MER-550-APP-1,REFERENCEID=txn-123,TXNAMT=500');
});

it('builds an RSA-signed ConnectIPS form initiation using Nepal dates', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-20 19:00:00', 'UTC'));

    try {
        $driver = connectipsTestDriver();
        $initiation = $driver->createPayment(
            PaymentRequest::make(Money::npr(150050), 'order-cips')
                ->description('Order #1')
                ->option('particulars', 'Policy 42')
        );
    } finally {
        CarbonImmutable::setTestNow();
    }

    $fields = $initiation->fields;

    expect($initiation->type)->toBe(InitiationType::FormPost)
        ->and($initiation->url)->toBe('https://uat.connectips.com/connectipswebgw/loginpage')
        ->and($initiation->reference)->toBe('order-cips')
        ->and($initiation->gatewayReference)->toBeNull()
        ->and($fields['MERCHANTID'])->toBe('550')
        ->and($fields['APPID'])->toBe('MER-550-APP-1')
        ->and($fields['APPNAME'])->toBe('Test Merchant')
        ->and($fields['TXNID'])->toBe('order-cips')
        ->and($fields['TXNDATE'])->toBe('21-12-2026')
        ->and($fields['TXNCRNCY'])->toBe('NPR')
        ->and($fields['TXNAMT'])->toBe('150050')
        ->and($fields['REFERENCEID'])->toBe('order-cips')
        ->and($fields['REMARKS'])->toBe('Order #1')
        ->and($fields['PARTICULARS'])->toBe('Policy 42')
        ->and($fields['TOKEN'])->toBeString()
        ->and(connectipsTestVerifySignature(connectipsTestInitiationMessage($fields), $fields['TOKEN']))->toBeTrue();
});

it('defaults ConnectIPS remarks and particulars from description, reference, and options', function (): void {
    $driver = connectipsTestDriver();

    $default = $driver->createPayment(PaymentRequest::make(Money::npr(1000), 'order-default'));
    $description = $driver->createPayment(PaymentRequest::make(Money::npr(1000), 'order-desc')->description('Described'));
    $remarks = $driver->createPayment(
        PaymentRequest::make(Money::npr(1000), 'order-remarks')->option('remarks', 'Custom remark')
    );
    $particulars = $driver->createPayment(
        PaymentRequest::make(Money::npr(1000), 'order-part')->option('remarks', 'Remark')->option('particulars', 'Custom particular')
    );
    $emptyOptions = $driver->createPayment(
        PaymentRequest::make(Money::npr(1000), 'order-empty')
            ->description('Description fallback')
            ->option('remarks', '')
            ->option('particulars', '')
    );

    expect($default->fields['REMARKS'])->toBe('order-default')
        ->and($default->fields['PARTICULARS'])->toBe('order-default')
        ->and($description->fields['REMARKS'])->toBe('Described')
        ->and($description->fields['PARTICULARS'])->toBe('Described')
        ->and($remarks->fields['REMARKS'])->toBe('Custom remark')
        ->and($remarks->fields['PARTICULARS'])->toBe('Custom remark')
        ->and($particulars->fields['REMARKS'])->toBe('Remark')
        ->and($particulars->fields['PARTICULARS'])->toBe('Custom particular')
        ->and($emptyOptions->fields['REMARKS'])->toBe('Description fallback')
        ->and($emptyOptions->fields['PARTICULARS'])->toBe('Description fallback');
});

it('validates ConnectIPS request references, remarks, particulars, and options', function (Closure $makeRequest): void {
    $driver = connectipsTestDriver();

    expect(fn () => $driver->createPayment($makeRequest()))
        ->toThrow(InvalidPaymentRequestException::class);
})->with([
    'reference too long' => [fn () => PaymentRequest::make(Money::npr(1000), str_repeat('a', 21))],
    'description too long for remarks' => [fn () => PaymentRequest::make(Money::npr(1000), 'order-1')->description(str_repeat('b', 51))],
    'remarks option too long' => [fn () => PaymentRequest::make(Money::npr(1000), 'order-1')->option('remarks', str_repeat('c', 51))],
    'particulars option too long' => [fn () => PaymentRequest::make(Money::npr(1000), 'order-1')->option('particulars', str_repeat('d', 101))],
    'remarks not string' => [fn () => PaymentRequest::make(Money::npr(1000), 'order-1')->option('remarks', ['x'])],
    'particulars not string' => [fn () => PaymentRequest::make(Money::npr(1000), 'order-1')->option('particulars', 123)],
    'zero amount' => [fn () => PaymentRequest::make(Money::npr(0), 'order-1')],
]);

it('validates ConnectIPS configuration and reports missing keys', function (): void {
    expect(fn () => connectipsTestDriver(['environment' => 'staging']))
        ->toThrow(DriverNotConfiguredException::class)
        ->and(fn () => connectipsTestDriver(['environment' => 'live', 'base_url' => null]))
        ->toThrow(DriverNotConfiguredException::class)
        ->and(fn () => connectipsTestDriver(['merchant_id' => 'ABC']))
        ->toThrow(DriverNotConfiguredException::class)
        ->and(fn () => connectipsTestDriver(['merchant_id' => str_repeat('1', 21)]))
        ->toThrow(DriverNotConfiguredException::class)
        ->and(fn () => connectipsTestDriver(['merchant_id' => null]))
        ->toThrow(DriverNotConfiguredException::class)
        ->and(fn () => connectipsTestDriver(['app_id' => str_repeat('A', 16)]))
        ->toThrow(DriverNotConfiguredException::class)
        ->and(fn () => connectipsTestDriver(['app_name' => str_repeat('B', 31)]))
        ->toThrow(DriverNotConfiguredException::class)
        ->and(fn () => connectipsTestDriver(['password' => '']))
        ->toThrow(DriverNotConfiguredException::class)
        ->and(fn () => connectipsTestDriver(['certificate_path' => null, 'private_key_path' => null]))
        ->toThrow(DriverNotConfiguredException::class);

    try {
        connectipsTestDriver(['environment' => 'staging']);
        $this->fail('Expected DriverNotConfiguredException was not thrown.');
    } catch (DriverNotConfiguredException $exception) {
        expect($exception->driver)->toBe('connectips')
            ->and($exception->missingKeys)->toBe(['payngin.drivers.connectips.environment']);
    }

    expect(fn () => connectipsTestDriver(['certificate_password' => null, 'private_key_path' => null]))
        ->toThrow(DriverNotConfiguredException::class);
});

it('supports ConnectIPS live, sandbox-default, overridden base URLs, and PEM private keys', function (): void {
    $sandboxDefault = connectipsTestDriver(['base_url' => null]);
    $sandboxInitiation = $sandboxDefault->createPayment(PaymentRequest::make(Money::npr(1000), 'order-sandbox'));

    expect($sandboxInitiation->url)->toBe('https://uat.connectips.com/connectipswebgw/loginpage');

    $live = connectipsTestDriver(['environment' => 'live', 'base_url' => 'https://login.connectips.com/']);
    $liveInitiation = $live->createPayment(PaymentRequest::make(Money::npr(1000), 'order-live'));

    expect($liveInitiation->url)->toBe('https://login.connectips.com/connectipswebgw/loginpage');

    $pem = connectipsTestDriver([
        'certificate_path' => null,
        'certificate_password' => null,
        'private_key_path' => connectipsTestFixtureDir().'/test-key.pem',
    ]);
    $pemInitiation = $pem->createPayment(PaymentRequest::make(Money::npr(1000), 'order-pem'));

    expect($pemInitiation->type)->toBe(InitiationType::FormPost)
        ->and(connectipsTestVerifySignature(connectipsTestInitiationMessage($pemInitiation->fields), $pemInitiation->fields['TOKEN']))->toBeTrue();
});

it('maps ConnectIPS signing failures during initiation to InitiationFailedException without secrets', function (): void {
    $driver = connectipsTestDriver(['certificate_password' => 'wrong-password']);

    try {
        $driver->createPayment(PaymentRequest::make(Money::npr(1000), 'order-fail-sign'));
        $this->fail('Expected InitiationFailedException was not thrown.');
    } catch (InitiationFailedException $exception) {
        expect($exception->gateway)->toBe('connectips')
            ->and($exception->getMessage())->not->toContain('wrong-password');
    }
});

it('verifies ConnectIPS callbacks via validatetxn with basic auth and a signed token', function (): void {
    $driver = connectipsTestDriver();
    $response = connectipsTestValidationResponse('order-cips');

    Http::fake([CONNECTIPS_VALIDATE_URL => Http::response($response)]);

    $result = $driver->verify(
        Request::create('/callback/connectips', 'GET', ['TXNID' => 'order-cips']),
        Money::npr(150050),
    );

    expect($result->status)->toBe(PaymentStatus::Paid)
        ->and($result->isPaid())->toBeTrue()
        ->and($result->amount)->toEqual(Money::npr(150050))
        ->and($result->reference)->toBe('order-cips')
        ->and($result->transactionId)->toBeNull()
        ->and($result->gatewayStatus)->toBe('SUCCESS')
        ->and($result->failureReason)->toBeNull()
        ->and($result->raw)->toBe($response);

    $expectedMessage = (new ConnectipsSigner)->validationMessage('550', 'MER-550-APP-1', 'order-cips', '150050');

    Http::assertSent(function (ClientRequest $request) use ($expectedMessage): bool {
        $data = $request->data();

        return $request->url() === CONNECTIPS_VALIDATE_URL
            && $request->method() === 'POST'
            && ($request->header('Authorization')[0] ?? null) === 'Basic '.base64_encode('MER-550-APP-1:api-password')
            && ($data['merchantId'] ?? null) === 550
            && ($data['appId'] ?? null) === 'MER-550-APP-1'
            && ($data['referenceId'] ?? null) === 'order-cips'
            && ($data['txnAmt'] ?? null) === 150050
            && is_string($data['token'] ?? null)
            && connectipsTestVerifySignature($expectedMessage, $data['token']);
    });

    Http::assertSentCount(1);
});

it('requires TXNID and amount for ConnectIPS verification and amount for lookup', function (): void {
    $driver = connectipsTestDriver();
    Http::fake();

    expect(fn () => $driver->verify(Request::create('/callback/connectips', 'GET', []), Money::npr(1000)))
        ->toThrow(InvalidCallbackException::class)
        ->and(fn () => $driver->verify(Request::create('/callback/connectips', 'GET', ['TXNID' => '']), Money::npr(1000)))
        ->toThrow(InvalidCallbackException::class)
        ->and(fn () => $driver->verify(Request::create('/callback/connectips', 'GET', ['TXNID' => 'order-cips']), null))
        ->toThrow(InvalidPaymentRequestException::class, 'ConnectIPS verification requires the payment amount.')
        ->and(fn () => $driver->lookup('order-cips'))
        ->toThrow(InvalidPaymentRequestException::class, 'ConnectIPS verification requires the payment amount.');

    Http::assertNothingSent();
});

it('looks up ConnectIPS status via validatetxn', function (): void {
    $driver = connectipsTestDriver();
    Http::fake([CONNECTIPS_VALIDATE_URL => Http::response(connectipsTestValidationResponse('order-lookup'))]);

    $result = $driver->lookup('order-lookup', Money::npr(12345));

    expect($result->status)->toBe(PaymentStatus::Paid)
        ->and($result->reference)->toBe('order-lookup')
        ->and($result->amount)->toEqual(Money::npr(150050));

    $expectedMessage = (new ConnectipsSigner)->validationMessage('550', 'MER-550-APP-1', 'order-lookup', '12345');

    Http::assertSent(function (ClientRequest $request) use ($expectedMessage): bool {
        $data = $request->data();

        return $request->url() === CONNECTIPS_VALIDATE_URL
            && ($data['referenceId'] ?? null) === 'order-lookup'
            && ($data['txnAmt'] ?? null) === 12345
            && connectipsTestVerifySignature($expectedMessage, (string) ($data['token'] ?? ''));
    });
});

it('maps ConnectIPS validatetxn responses to unified statuses', function (array $overrides, PaymentStatus $expected, ?string $failureReason, ?Money $expectedAmount = null): void {
    $driver = connectipsTestDriver();
    Http::fake([CONNECTIPS_VALIDATE_URL => Http::response(connectipsTestValidationResponse('order-cips', $overrides))]);

    $result = $driver->verify(
        Request::create('/callback/connectips', 'GET', ['TXNID' => 'order-cips']),
        Money::npr(150050),
    );

    expect($result->status)->toBe($expected)
        ->and($result->failureReason)->toBe($failureReason)
        ->and($result->reference)->toBe('order-cips')
        ->and($result->transactionId)->toBeNull()
        ->and($result->amount)->toEqual($expectedAmount);
})->with([
    'success string amount' => [['txnAmt' => '150050'], PaymentStatus::Paid, null, Money::npr(150050)],
    'success int amount' => [['txnAmt' => 150050], PaymentStatus::Paid, null, Money::npr(150050)],
    'success decimal zero amount' => [['txnAmt' => '150050.00'], PaymentStatus::Paid, null, Money::npr(150050)],
    'success lowercase status' => [['status' => 'success'], PaymentStatus::Paid, null, Money::npr(150050)],
    'success missing amount' => [['txnAmt' => null], PaymentStatus::Paid, null, null],
    'success invalid fractional amount' => [['txnAmt' => '150050.50'], PaymentStatus::Paid, null, null],
    'success invalid amount' => [['txnAmt' => 'abc'], PaymentStatus::Paid, null, null],
    'failed' => [['status' => 'FAILED', 'statusDesc' => 'TRANSACTION UNSUCCESSFUL'], PaymentStatus::Failed, 'failed', Money::npr(150050)],
    'error' => [['status' => 'ERROR', 'statusDesc' => 'TRANSACTION NOT FOUND'], PaymentStatus::Failed, 'error', Money::npr(150050)],
    'pending' => [['status' => 'PENDING'], PaymentStatus::Pending, null, Money::npr(150050)],
    'initiated' => [['status' => 'INITIATED'], PaymentStatus::Pending, null, Money::npr(150050)],
    'processing' => [['status' => 'PROCESSING'], PaymentStatus::Pending, null, Money::npr(150050)],
    'unknown status' => [['status' => 'WEIRD'], PaymentStatus::Ambiguous, 'ambiguous_status', Money::npr(150050)],
    'missing status' => [['status' => null], PaymentStatus::Ambiguous, 'unexpected_response', null],
    'empty status' => [['status' => ''], PaymentStatus::Ambiguous, 'unexpected_response', null],
    'non-string status' => [['status' => 123], PaymentStatus::Ambiguous, 'unexpected_response', null],
    'reference mismatch' => [['referenceId' => 'OTHERREFERENCE123456'], PaymentStatus::Ambiguous, 'reference_mismatch', null],
    'empty reference id allowed' => [['referenceId' => ''], PaymentStatus::Paid, null, Money::npr(150050)],
]);

it('raises VerificationTransportException for ConnectIPS validation failures', function (Closure $fake): void {
    $driver = connectipsTestDriver();
    $fake();

    expect(fn () => $driver->lookup('order-cips', Money::npr(150050)))
        ->toThrow(VerificationTransportException::class);
})->with([
    'http 500' => [fn () => Http::fake(['*' => Http::response([], 500)])],
    'http 401' => [fn () => Http::fake(['*' => Http::response(['error' => 'unauthorized'], 401)])],
    'http 404' => [fn () => Http::fake(['*' => Http::response([], 404)])],
    'malformed body' => [fn () => Http::fake(['*' => Http::response('not-json', 200, ['Content-Type' => 'text/html'])])],
    'connection error' => [fn () => Http::fake(fn () => throw new ConnectionException('down'))],
]);

it('declares ConnectIPS capabilities', function (): void {
    $driver = connectipsTestDriver();
    $capabilities = $driver->capabilities();

    expect($driver->name())->toBe('connectips')
        ->and($capabilities->refunds)->toBeFalse()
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

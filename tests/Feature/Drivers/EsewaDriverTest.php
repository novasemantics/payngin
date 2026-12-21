<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Novasemantics\Payngin\Data\PaymentRequest;
use Novasemantics\Payngin\Drivers\Esewa\EsewaDriver;
use Novasemantics\Payngin\Drivers\Esewa\EsewaSigner;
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

const ESEWA_TEST_PRODUCT_CODE = 'EPAYTEST';

const ESEWA_TEST_SECRET = '8gBm/:&EnhH.1/q';

const ESEWA_STATUS_URL = 'https://rc.esewa.com.np/api/epay/transaction/status/';

function esewaTestDriver(array $config = []): EsewaDriver
{
    return new EsewaDriver(new DriverConfig('esewa', array_merge([
        'environment' => 'sandbox',
        'product_code' => ESEWA_TEST_PRODUCT_CODE,
        'secret_key' => ESEWA_TEST_SECRET,
    ], $config)));
}

function esewaTestSignedData(array $data, string $secret = ESEWA_TEST_SECRET): string
{
    $fieldNames = $data['signed_field_names'] ?? 'transaction_code,status,total_amount,transaction_uuid,product_code';
    $parts = [];

    foreach (explode(',', $fieldNames) as $name) {
        $parts[] = $name.'='.($data[$name] ?? '');
    }

    $data['signature'] = base64_encode(hash_hmac('sha256', implode(',', $parts), $secret, true));

    return base64_encode((string) json_encode($data));
}

function esewaTestCallbackData(array $overrides = []): array
{
    return array_merge([
        'transaction_code' => 'TC123',
        'status' => 'COMPLETE',
        'total_amount' => '1500.50',
        'transaction_uuid' => 'order-esewa',
        'product_code' => ESEWA_TEST_PRODUCT_CODE,
        'signed_field_names' => 'transaction_code,status,total_amount,transaction_uuid,product_code',
    ], $overrides);
}

it('builds a signed eSewa form initiation with exact fields', function (): void {
    $driver = esewaTestDriver();

    $initiation = $driver->createPayment(
        PaymentRequest::make(Money::npr(150050), 'order-esewa')
            ->successUrl('https://shop.test/success')
            ->failureUrl('https://shop.test/failure')
            ->option('properties', ['custom1' => 'value1', 'custom2' => 'value2'])
    );

    $expectedSignature = base64_encode(hash_hmac(
        'sha256',
        'total_amount=1500.50,transaction_uuid=order-esewa,product_code=EPAYTEST',
        ESEWA_TEST_SECRET,
        true,
    ));

    expect($initiation->type)->toBe(InitiationType::FormPost)
        ->and($initiation->url)->toBe('https://rc-epay.esewa.com.np/api/epay/main/v2/form')
        ->and($initiation->reference)->toBe('order-esewa')
        ->and($initiation->gatewayReference)->toBeNull()
        ->and($initiation->fields)->toBe([
            'amount' => '1500.50',
            'tax_amount' => '0',
            'product_service_charge' => '0',
            'product_delivery_charge' => '0',
            'total_amount' => '1500.50',
            'transaction_uuid' => 'order-esewa',
            'product_code' => 'EPAYTEST',
            'success_url' => 'https://shop.test/success',
            'failure_url' => 'https://shop.test/failure',
            'signed_field_names' => 'total_amount,transaction_uuid,product_code',
            'signature' => $expectedSignature,
            'properties[custom1]' => 'value1',
            'properties[custom2]' => 'value2',
        ]);
});

it('uses returnUrl for both eSewa return fields and trims total amount decimals', function (): void {
    $driver = esewaTestDriver();

    $initiation = $driver->createPayment(
        PaymentRequest::make(Money::npr(150000), 'order-return')
            ->returnUrl('https://shop.test/after')
    );

    expect($initiation->fields['total_amount'])->toBe('1500.00')
        ->and($initiation->fields['amount'])->toBe('1500.00')
        ->and($initiation->fields['success_url'])->toBe('https://shop.test/after')
        ->and($initiation->fields['failure_url'])->toBe('https://shop.test/after')
        ->and($initiation->fields['signature'])->toBe(base64_encode(hash_hmac(
            'sha256',
            'total_amount=1500.00,transaction_uuid=order-return,product_code=EPAYTEST',
            ESEWA_TEST_SECRET,
            true,
        )));
});

it('uses live and overridden eSewa URLs', function (): void {
    $live = esewaTestDriver(['environment' => 'live']);
    $initiation = $live->createPayment(
        PaymentRequest::make(Money::npr(1000), 'order-live')->returnUrl('https://shop.test/return')
    );

    expect($initiation->url)->toBe('https://epay.esewa.com.np/api/epay/main/v2/form');

    Http::fake([
        'https://epay.esewa.com.np/api/epay/transaction/status/*' => Http::response([
            'product_code' => ESEWA_TEST_PRODUCT_CODE,
            'transaction_uuid' => 'order-live',
            'total_amount' => '10.00',
            'status' => 'COMPLETE',
            'ref_id' => 'REF-LIVE',
        ]),
    ]);

    $result = $live->lookup('order-live', Money::npr(1000));

    expect($result->status)->toBe(PaymentStatus::Paid)
        ->and($result->transactionId)->toBe('REF-LIVE');

    Http::assertSent(fn (ClientRequest $request): bool => str_starts_with(
        $request->url(),
        'https://epay.esewa.com.np/api/epay/transaction/status/'
    ));

    $custom = esewaTestDriver([
        'form_url' => 'https://custom.test/form',
        'status_url' => 'https://custom.test/status',
    ]);
    $customInitiation = $custom->createPayment(
        PaymentRequest::make(Money::npr(1000), 'order-custom')->returnUrl('https://shop.test/return')
    );

    expect($customInitiation->url)->toBe('https://custom.test/form');

    Http::fake([
        'https://custom.test/status*' => Http::response([
            'transaction_uuid' => 'order-custom',
            'total_amount' => '10.00',
            'status' => 'PENDING',
        ]),
    ]);

    expect($custom->lookup('order-custom', Money::npr(1000))->status)->toBe(PaymentStatus::Pending);

    Http::assertSent(fn (ClientRequest $request): bool => str_starts_with($request->url(), 'https://custom.test/status'));
});

it('validates eSewa payment request references, URLs, and properties', function (Closure $makeRequest): void {
    $driver = esewaTestDriver();

    expect(fn () => $driver->createPayment($makeRequest()))
        ->toThrow(InvalidPaymentRequestException::class);
})->with([
    'reference space' => [fn () => PaymentRequest::make(Money::npr(1000), 'order esewa')->returnUrl('https://shop.test/return')],
    'reference underscore' => [fn () => PaymentRequest::make(Money::npr(1000), 'order_esewa')->returnUrl('https://shop.test/return')],
    'reference unicode' => [fn () => PaymentRequest::make(Money::npr(1000), 'order-é')->returnUrl('https://shop.test/return')],
    'missing successUrl' => [fn () => PaymentRequest::make(Money::npr(1000), 'order-1')->failureUrl('https://shop.test/failure')],
    'missing failureUrl' => [fn () => PaymentRequest::make(Money::npr(1000), 'order-1')->successUrl('https://shop.test/success')],
    'missing both URLs' => [fn () => PaymentRequest::make(Money::npr(1000), 'order-1')],
    'properties not array' => [fn () => PaymentRequest::make(Money::npr(1000), 'order-1')->returnUrl('https://shop.test/return')->option('properties', 'nope')],
    'properties too many' => [fn () => PaymentRequest::make(Money::npr(1000), 'order-1')->returnUrl('https://shop.test/return')->option('properties', ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4])],
    'properties nested value' => [fn () => PaymentRequest::make(Money::npr(1000), 'order-1')->returnUrl('https://shop.test/return')->option('properties', ['a' => ['nested']])],
    'properties empty key' => [fn () => PaymentRequest::make(Money::npr(1000), 'order-1')->returnUrl('https://shop.test/return')->option('properties', ['' => 'value'])],
    'properties numeric key' => [fn () => PaymentRequest::make(Money::npr(1000), 'order-1')->returnUrl('https://shop.test/return')->option('properties', ['value'])],
]);

it('rejects zero amounts and invalid URLs through PaymentRequest', function (): void {
    expect(fn () => PaymentRequest::make(Money::npr(0), 'order-zero'))->toThrow(InvalidPaymentRequestException::class)
        ->and(fn () => PaymentRequest::make(Money::npr(1000), 'order-1')->returnUrl('ftp://shop.test/return'))->toThrow(InvalidPaymentRequestException::class)
        ->and(fn () => PaymentRequest::make(Money::npr(1000), 'order-1')->returnUrl('not-a-url'))->toThrow(InvalidPaymentRequestException::class);
});

it('signs and verifies eSewa payloads with the signer', function (): void {
    $signer = new EsewaSigner;

    $signature = $signer->signRequest('100.00', 'order-123', 'EPAYTEST', ESEWA_TEST_SECRET);
    $expected = base64_encode(hash_hmac(
        'sha256',
        'total_amount=100.00,transaction_uuid=order-123,product_code=EPAYTEST',
        ESEWA_TEST_SECRET,
        true,
    ));

    expect($signature)->toBe($expected);

    $data = [
        'transaction_code' => 'TC1',
        'status' => 'COMPLETE',
        'total_amount' => '100.00',
        'transaction_uuid' => 'order-123',
        'product_code' => 'EPAYTEST',
        'signed_field_names' => 'transaction_code,status,total_amount,transaction_uuid,product_code',
    ];

    $parts = [];

    foreach (explode(',', $data['signed_field_names']) as $name) {
        $parts[] = $name.'='.$data[$name];
    }

    $data['signature'] = base64_encode(hash_hmac('sha256', implode(',', $parts), ESEWA_TEST_SECRET, true));

    expect($signer->verifyResponse($data, ESEWA_TEST_SECRET))->toBeTrue()
        ->and($signer->verifyResponse(['signature' => 'bad'] + $data, ESEWA_TEST_SECRET))->toBeFalse()
        ->and($signer->verifyResponse(['total_amount' => '100.01'] + $data, ESEWA_TEST_SECRET))->toBeFalse()
        ->and($signer->verifyResponse(['signed_field_names' => 'missing_field'] + $data, ESEWA_TEST_SECRET))->toBeFalse()
        ->and($signer->verifyResponse(['signed_field_names' => 'transaction_code,status'] + $data, ESEWA_TEST_SECRET))->toBeFalse()
        ->and($signer->verifyResponse(['signature' => ''] + $data, ESEWA_TEST_SECRET))->toBeFalse();
});

it('verifies a signed eSewa callback and maps COMPLETE to paid', function (): void {
    $driver = esewaTestDriver();
    $data = esewaTestCallbackData();

    Http::fake([
        ESEWA_STATUS_URL.'*' => Http::response([
            'product_code' => ESEWA_TEST_PRODUCT_CODE,
            'transaction_uuid' => 'order-esewa',
            'total_amount' => '1500.50',
            'status' => 'COMPLETE',
            'ref_id' => 'REF-123',
        ]),
    ]);

    $result = $driver->verify(Request::create('/callback/esewa', 'GET', [
        'data' => esewaTestSignedData($data),
    ]));

    expect($result->status)->toBe(PaymentStatus::Paid)
        ->and($result->isPaid())->toBeTrue()
        ->and($result->amount)->toEqual(Money::npr(150050))
        ->and($result->reference)->toBe('order-esewa')
        ->and($result->transactionId)->toBe('REF-123')
        ->and($result->gatewayStatus)->toBe('COMPLETE')
        ->and($result->failureReason)->toBeNull()
        ->and($result->raw)->toHaveKeys(['callback', 'status'])
        ->and($result->raw['callback'])->toMatchArray($data)
        ->and($result->raw['callback']['signature'] ?? null)->toBeString()
        ->and($result->raw['status']['ref_id'])->toBe('REF-123');

    Http::assertSent(function (ClientRequest $request): bool {
        $query = [];
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return str_starts_with($request->url(), ESEWA_STATUS_URL)
            && $request->method() === 'GET'
            && ($query['product_code'] ?? null) === ESEWA_TEST_PRODUCT_CODE
            && ($query['total_amount'] ?? null) === '1500.50'
            && ($query['transaction_uuid'] ?? null) === 'order-esewa';
    });
});

it('uses the provided amount for the eSewa status query during verify', function (): void {
    $driver = esewaTestDriver();
    $data = esewaTestCallbackData(['total_amount' => '1500.50']);

    Http::fake([
        ESEWA_STATUS_URL.'*' => Http::response([
            'transaction_uuid' => 'order-esewa',
            'total_amount' => '1500.00',
            'status' => 'COMPLETE',
            'ref_id' => 'REF-456',
        ]),
    ]);

    $result = $driver->verify(
        Request::create('/callback/esewa', 'GET', ['data' => esewaTestSignedData($data)]),
        Money::npr(150000),
    );

    expect($result->status)->toBe(PaymentStatus::Paid)
        ->and($result->amount)->toEqual(Money::npr(150050));

    Http::assertSent(function (ClientRequest $request): bool {
        $query = [];
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return ($query['total_amount'] ?? null) === '1500.00';
    });
});

it('handles eSewa amounts formatted with thousands separators', function (): void {
    $driver = esewaTestDriver();
    $data = esewaTestCallbackData(['total_amount' => '1,000.0']);

    Http::fake([
        ESEWA_STATUS_URL.'*' => Http::response([
            'product_code' => ESEWA_TEST_PRODUCT_CODE,
            'transaction_uuid' => 'order-esewa',
            'total_amount' => '1,000.0',
            'status' => 'COMPLETE',
            'ref_id' => 'REF-COMMA',
        ]),
    ]);

    $result = $driver->verify(Request::create('/callback/esewa', 'GET', [
        'data' => esewaTestSignedData($data),
    ]));

    expect($result->status)->toBe(PaymentStatus::Paid)
        ->and($result->amount)->toEqual(Money::npr(100000))
        ->and($result->reference)->toBe('order-esewa')
        ->and($result->transactionId)->toBe('REF-COMMA');

    Http::assertSent(function (ClientRequest $request): bool {
        $query = [];
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        // Canonical amount sent to the status API (no commas, two decimals).
        return ($query['total_amount'] ?? null) === '1000.00';
    });

});

it('parses comma formatted lookup amounts', function (): void {
    $driver = esewaTestDriver();

    Http::fake([
        ESEWA_STATUS_URL.'*' => Http::response([
            'product_code' => ESEWA_TEST_PRODUCT_CODE,
            'transaction_uuid' => 'order-lookup',
            'total_amount' => '1,500.50',
            'status' => 'COMPLETE',
            'ref_id' => 'REF-COMMA-2',
        ]),
    ]);

    $lookup = $driver->lookup('order-lookup', Money::npr(150050));

    expect($lookup->status)->toBe(PaymentStatus::Paid)
        ->and($lookup->amount)->toEqual(Money::npr(150050));
});

it('rejects malformed or invalid eSewa callbacks before calling the status API', function (string $case, string $exception, ?string $messageContains = null): void {
    $driver = esewaTestDriver();
    Http::fake();

    $callback = fn (string $encoded): Request => Request::create('/callback/esewa', 'GET', ['data' => $encoded]);

    $request = match ($case) {
        'missing_data' => Request::create('/callback/esewa', 'GET'),
        'invalid_base64' => $callback('!!!not-base64!!!'),
        'invalid_json' => $callback(base64_encode('not json')),
        'json_not_object' => $callback(base64_encode('"string"')),
        'bad_signature' => $callback(esewaTestSignedData(esewaTestCallbackData(), 'wrong-secret')),
        'missing_signature' => $callback(base64_encode((string) json_encode(esewaTestCallbackData()))),
        'product_mismatch' => $callback(esewaTestSignedData(esewaTestCallbackData(['product_code' => 'OTHER']))),
        'missing_uuid' => $callback(esewaTestSignedData(esewaTestCallbackData(['transaction_uuid' => '']))),
        'invalid_amount' => $callback(esewaTestSignedData(esewaTestCallbackData(['total_amount' => 'abc']))),
        'missing_amount' => (function (): Request {
            $data = esewaTestCallbackData();
            unset($data['total_amount']);

            return Request::create('/callback/esewa', 'GET', ['data' => esewaTestSignedData($data)]);
        })(),
        default => throw new LogicException('Unknown case.'),
    };

    if ($messageContains === null) {
        expect(fn () => $driver->verify($request))->toThrow($exception);
    } else {
        expect(fn () => $driver->verify($request))->toThrow($exception, $messageContains);
    }

    Http::assertNothingSent();
})->with([
    'missing data' => ['missing_data', InvalidCallbackException::class, 'Missing eSewa callback data'],
    'invalid base64' => ['invalid_base64', InvalidCallbackException::class],
    'invalid json' => ['invalid_json', InvalidCallbackException::class],
    'json not object' => ['json_not_object', InvalidCallbackException::class],
    'bad signature' => ['bad_signature', InvalidSignatureException::class],
    'missing signature' => ['missing_signature', InvalidSignatureException::class],
    'product mismatch' => ['product_mismatch', InvalidCallbackException::class],
    'missing uuid' => ['missing_uuid', InvalidCallbackException::class],
    'invalid amount' => ['invalid_amount', InvalidCallbackException::class],
    'missing amount' => ['missing_amount', InvalidCallbackException::class],
]);

it('raises VerificationTransportException for eSewa status API failures', function (Closure $fake): void {
    $driver = esewaTestDriver();
    $fake();

    expect(fn () => $driver->verify(Request::create('/callback/esewa', 'GET', [
        'data' => esewaTestSignedData(esewaTestCallbackData()),
    ])))->toThrow(VerificationTransportException::class);
})->with([
    'http 500' => [fn () => Http::fake(['*' => Http::response([], 500)])],
    'http 401' => [fn () => Http::fake(['*' => Http::response(['error' => 'unauthorized'], 401)])],
    'malformed body' => [fn () => Http::fake(['*' => Http::response('not-json', 200, ['Content-Type' => 'text/html'])])],
    'connection error' => [fn () => Http::fake(fn () => throw new ConnectionException('down'))],
]);

it('requires the amount for eSewa lookup', function (): void {
    $driver = esewaTestDriver();
    Http::fake();

    expect(fn () => $driver->lookup('order-esewa'))->toThrow(InvalidPaymentRequestException::class);

    Http::assertNothingSent();
});

it('maps eSewa status API responses to unified statuses', function (array $statusPayload, PaymentStatus $expected, ?string $failureReason, ?string $expectedGatewayStatus = null): void {
    $driver = esewaTestDriver();

    Http::fake([
        ESEWA_STATUS_URL.'*' => Http::response($statusPayload),
    ]);

    $result = $driver->lookup('txn-123', Money::npr(150050));

    expect($result->status)->toBe($expected)
        ->and($result->failureReason)->toBe($failureReason)
        ->and($result->reference)->toBe('txn-123');

    if ($expectedGatewayStatus !== null) {
        expect($result->gatewayStatus)->toBe($expectedGatewayStatus);
    }
})->with([
    'complete' => [['status' => 'COMPLETE', 'total_amount' => '1500.50', 'ref_id' => 'REF1'], PaymentStatus::Paid, null, 'COMPLETE'],
    'complete numeric amount' => [['status' => 'COMPLETE', 'total_amount' => 100.0, 'ref_id' => 'REF1'], PaymentStatus::Paid, null, 'COMPLETE'],
    'not found numeric amount' => [['product_code' => 'EPAYTEST', 'transaction_uuid' => 'txn-123', 'total_amount' => 100.0, 'status' => 'NOT_FOUND', 'ref_id' => null], PaymentStatus::Failed, 'not_found', 'NOT_FOUND'],
    'pending' => [['status' => 'PENDING', 'total_amount' => '1500.50'], PaymentStatus::Pending, null, 'PENDING'],
    'ambiguous' => [['status' => 'AMBIGUOUS', 'total_amount' => '1500.50'], PaymentStatus::Ambiguous, 'ambiguous_status', 'AMBIGUOUS'],
    'not found' => [['status' => 'NOT_FOUND'], PaymentStatus::Failed, 'not_found', 'NOT_FOUND'],
    'canceled' => [['status' => 'CANCELED'], PaymentStatus::Canceled, 'canceled', 'CANCELED'],
    'full refund' => [['status' => 'FULL_REFUND', 'total_amount' => '1500.50'], PaymentStatus::Refunded, null, 'FULL_REFUND'],
    'partial refund' => [['status' => 'PARTIAL_REFUND', 'total_amount' => '1500.50'], PaymentStatus::PartiallyRefunded, null, 'PARTIAL_REFUND'],
    'unknown status' => [['status' => 'WEIRD'], PaymentStatus::Ambiguous, 'ambiguous_status', 'WEIRD'],
    'service unavailable code 0' => [['code' => 0, 'error_message' => 'Service is unavailable'], PaymentStatus::Ambiguous, 'service_unavailable'],
    'service unavailable error message' => [['error_message' => 'Maintenance'], PaymentStatus::Ambiguous, 'service_unavailable'],
    'missing status' => [['total_amount' => '1500.50'], PaymentStatus::Ambiguous, 'unexpected_response'],
    'empty status' => [['status' => '', 'code' => 0], PaymentStatus::Ambiguous, 'service_unavailable'],
]);

it('looks up eSewa status with the correct query and parses amounts', function (): void {
    $driver = esewaTestDriver();

    Http::fake([
        ESEWA_STATUS_URL.'*' => Http::response([
            'product_code' => ESEWA_TEST_PRODUCT_CODE,
            'transaction_uuid' => 'txn-123',
            'total_amount' => '1500.50',
            'status' => 'COMPLETE',
            'ref_id' => 'REF-999',
        ]),
    ]);

    $result = $driver->lookup('txn-123', Money::npr(150050));

    expect($result->status)->toBe(PaymentStatus::Paid)
        ->and($result->amount)->toEqual(Money::npr(150050))
        ->and($result->reference)->toBe('txn-123')
        ->and($result->transactionId)->toBe('REF-999')
        ->and($result->gatewayStatus)->toBe('COMPLETE')
        ->and($result->failureReason)->toBeNull()
        ->and($result->raw['transaction_uuid'])->toBe('txn-123');

    Http::assertSent(function (ClientRequest $request): bool {
        $query = [];
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return str_starts_with($request->url(), ESEWA_STATUS_URL)
            && $request->method() === 'GET'
            && ($query['product_code'] ?? null) === ESEWA_TEST_PRODUCT_CODE
            && ($query['total_amount'] ?? null) === '1500.50'
            && ($query['transaction_uuid'] ?? null) === 'txn-123';
    });

});

it('maps eSewa alternate amount and reference fields from status responses', function (): void {
    $driver = esewaTestDriver();

    Http::fake([
        ESEWA_STATUS_URL.'*' => Http::response([
            'transaction_uuid' => 'txn-123',
            'totalAmount' => '1500.00',
            'status' => 'COMPLETE',
            'refId' => 'REF-ALT',
        ]),
    ]);

    $alt = $driver->lookup('txn-123', Money::npr(150050));

    expect($alt->amount)->toEqual(Money::npr(150000))
        ->and($alt->transactionId)->toBe('REF-ALT');
});

it('returns a null amount for invalid eSewa status response amounts', function (): void {
    $driver = esewaTestDriver();

    Http::fake([
        ESEWA_STATUS_URL.'*' => Http::response([
            'transaction_uuid' => 'txn-123',
            'total_amount' => 'not-an-amount',
            'status' => 'COMPLETE',
        ]),
    ]);

    $invalidAmount = $driver->lookup('txn-123', Money::npr(150050));

    expect($invalidAmount->status)->toBe(PaymentStatus::Paid)
        ->and($invalidAmount->amount)->toBeNull()
        ->and($invalidAmount->transactionId)->toBeNull();
});

it('raises VerificationTransportException for eSewa lookup failures', function (Closure $fake): void {
    $driver = esewaTestDriver();
    $fake();

    expect(fn () => $driver->lookup('txn-123', Money::npr(150050)))
        ->toThrow(VerificationTransportException::class);
})->with([
    'http 500' => [fn () => Http::fake(['*' => Http::response([], 500)])],
    'http 404' => [fn () => Http::fake(['*' => Http::response([], 404)])],
    'malformed body' => [fn () => Http::fake(['*' => Http::response('not-json', 200)])],
    'connection error' => [fn () => Http::fake(fn () => throw new ConnectionException('down'))],
]);

it('validates eSewa configuration and declares capabilities', function (): void {
    expect(fn () => esewaTestDriver(['product_code' => '']))->toThrow(DriverNotConfiguredException::class)
        ->and(fn () => esewaTestDriver(['secret_key' => '']))->toThrow(DriverNotConfiguredException::class)
        ->and(fn () => esewaTestDriver(['environment' => 'staging']))->toThrow(DriverNotConfiguredException::class);

    $driver = esewaTestDriver();
    $capabilities = $driver->capabilities();

    expect($driver->name())->toBe('esewa')
        ->and($driver->config()->driver)->toBe('esewa')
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

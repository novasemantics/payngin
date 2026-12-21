<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Novasemantics\Payngin\Data\PaymentRequest;
use Novasemantics\Payngin\Data\RefundRequest;
use Novasemantics\Payngin\Drivers\Khalti\KhaltiDriver;
use Novasemantics\Payngin\Enums\InitiationType;
use Novasemantics\Payngin\Enums\PaymentStatus;
use Novasemantics\Payngin\Enums\RefundStatus;
use Novasemantics\Payngin\Exceptions\DriverNotConfiguredException;
use Novasemantics\Payngin\Exceptions\InitiationFailedException;
use Novasemantics\Payngin\Exceptions\InvalidCallbackException;
use Novasemantics\Payngin\Exceptions\InvalidPaymentRequestException;
use Novasemantics\Payngin\Exceptions\RefundFailedException;
use Novasemantics\Payngin\Exceptions\VerificationTransportException;
use Novasemantics\Payngin\Money\Money;
use Novasemantics\Payngin\Support\Capability;
use Novasemantics\Payngin\Support\DriverConfig;

const KHALTI_INITIATE_URL = 'https://dev.khalti.com/api/v2/epayment/initiate/';

const KHALTI_LOOKUP_URL = 'https://dev.khalti.com/api/v2/epayment/lookup/';

function khaltiTestDriver(array $config = []): KhaltiDriver
{
    return new KhaltiDriver(new DriverConfig('khalti', array_merge([
        'environment' => 'sandbox',
        'secret_key' => 'test-secret-key',
        'website_url' => 'https://shop.test',
    ], $config)));
}

function khaltiTestInitiationResponse(array $overrides = []): array
{
    return array_merge([
        'pidx' => 'PIDX123',
        'payment_url' => 'https://test-pay.khalti.com/?pidx=PIDX123',
        'expires_at' => '2026-12-20T17:45:00+05:45',
        'expires_in' => 1800,
    ], $overrides);
}

it('initiates a Khalti payment with the exact payload, header, and redirect', function (): void {
    $driver = khaltiTestDriver();

    Http::fake([
        KHALTI_INITIATE_URL => Http::response(khaltiTestInitiationResponse()),
    ]);

    $initiation = $driver->createPayment(
        PaymentRequest::make(Money::npr(150050), 'order-kh')
            ->description('Order #1')
            ->customer('Ram Bahadur', 'ram@example.com', '9800000000')
            ->successUrl('https://shop.test/success')
            ->failureUrl('https://shop.test/failure')
            ->option('amount_breakdown', [['label' => 'Item', 'amount' => 150050]])
            ->option('product_details', [['identity' => 'SKU1', 'name' => 'Item', 'total_price' => 150050, 'quantity' => 1, 'unit_price' => 150050]])
            ->option('merchant_fields', ['merchant_username' => 'ram', 'merchant_extra' => 'abc'])
    );

    expect($initiation->type)->toBe(InitiationType::Redirect)
        ->and($initiation->url)->toBe('https://test-pay.khalti.com/?pidx=PIDX123')
        ->and($initiation->reference)->toBe('order-kh')
        ->and($initiation->gatewayReference)->toBe('PIDX123');

    Http::assertSent(function (ClientRequest $request): bool {
        $data = $request->data();

        return $request->url() === KHALTI_INITIATE_URL
            && $request->method() === 'POST'
            && ($request->header('Authorization')[0] ?? null) === 'Key test-secret-key'
            && ($data['return_url'] ?? null) === 'https://shop.test/success'
            && ($data['website_url'] ?? null) === 'https://shop.test'
            && ($data['amount'] ?? null) === 150050
            && ($data['purchase_order_id'] ?? null) === 'order-kh'
            && ($data['purchase_order_name'] ?? null) === 'Order #1'
            && ($data['customer_info'] ?? null) === ['name' => 'Ram Bahadur', 'email' => 'ram@example.com', 'phone' => '9800000000']
            && ($data['amount_breakdown'] ?? null) === [['label' => 'Item', 'amount' => 150050]]
            && count($data['product_details'] ?? []) === 1
            && ($data['merchant_username'] ?? null) === 'ram'
            && ($data['merchant_extra'] ?? null) === 'abc';
    });
});

it('falls back to failureUrl for return_url and reference for the order name', function (): void {
    $driver = khaltiTestDriver();

    Http::fake([KHALTI_INITIATE_URL => Http::response(khaltiTestInitiationResponse())]);

    $driver->createPayment(
        PaymentRequest::make(Money::npr(1000), 'order-fallback')
            ->failureUrl('https://shop.test/failure')
    );

    Http::assertSent(function (ClientRequest $request): bool {
        $data = $request->data();

        return ($data['return_url'] ?? null) === 'https://shop.test/failure'
            && ($data['purchase_order_name'] ?? null) === 'order-fallback'
            && ! isset($data['customer_info'])
            && ! isset($data['amount_breakdown'])
            && ! isset($data['product_details']);
    });
});

it('uses Khalti live and overridden base URLs', function (): void {
    Http::fake(['*' => Http::response(khaltiTestInitiationResponse())]);

    $live = khaltiTestDriver(['environment' => 'live']);
    $live->createPayment(PaymentRequest::make(Money::npr(2000), 'order-live')->returnUrl('https://shop.test/r'));

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://khalti.com/api/v2/epayment/initiate/');

    $custom = khaltiTestDriver(['base_url' => 'https://proxy.test:8443/custom/api/v2/']);
    $custom->createPayment(PaymentRequest::make(Money::npr(2000), 'order-custom')->returnUrl('https://shop.test/r'));

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://proxy.test:8443/custom/api/v2/epayment/initiate/');
});

it('maps Khalti initiation failures safely to InitiationFailedException', function (Closure $fake, string $messageContains): void {
    $driver = khaltiTestDriver();
    $fake();

    try {
        $driver->createPayment(PaymentRequest::make(Money::npr(2000), 'order-fail')->returnUrl('https://shop.test/r'));
        $this->fail('Expected InitiationFailedException was not thrown.');
    } catch (InitiationFailedException $exception) {
        expect($exception->gateway)->toBe('khalti')
            ->and($exception->getMessage())->toContain($messageContains);
    }

})->with([
    'validation error' => [
        fn () => Http::fake(['*' => Http::response([
            'amount' => ['Amount should be greater than Rs. 10, that is 1000 minor units.'],
            'error_key' => 'validation_error',
        ], 400)]),
        'greater than Rs. 10',
    ],
    'invalid token' => [
        fn () => Http::fake(['*' => Http::response(['detail' => 'Invalid token.'], 401)]),
        'Invalid token.',
    ],
    'server error' => [
        fn () => Http::fake(['*' => Http::response([], 500)]),
        'HTTP 500',
    ],
    'connection error' => [
        fn () => Http::fake(fn () => throw new ConnectionException('timeout')),
        'Could not reach Khalti.',
    ],
    'invalid response missing payment url' => [
        fn () => Http::fake(['*' => Http::response(['pidx' => 'ONLY-PIDX'])]),
        'invalid initiation response',
    ],
    'invalid response missing pidx' => [
        fn () => Http::fake(['*' => Http::response(['payment_url' => 'https://pay.test'])]),
        'invalid initiation response',
    ],
    'invalid response non-json' => [
        fn () => Http::fake(['*' => Http::response('not-json', 200)]),
        'invalid initiation response',
    ],
]);

it('never includes the Khalti secret key in initiation failure messages', function (): void {
    $driver = khaltiTestDriver(['secret_key' => 'super-secret-khalti-key']);

    Http::fake([
        KHALTI_INITIATE_URL => Http::response([
            'detail' => 'Rejected token super-secret-khalti-key',
        ], 401),
    ]);

    try {
        $driver->createPayment(PaymentRequest::make(Money::npr(2000), 'order-secret')->returnUrl('https://shop.test/r'));
        $this->fail('Expected InitiationFailedException was not thrown.');
    } catch (InitiationFailedException $exception) {
        expect($exception->getMessage())
            ->toContain('Rejected token')
            ->not->toContain('super-secret-khalti-key');
    }
});

it('enforces the Khalti minimum amount and validates options before calling the API', function (): void {
    $driver = khaltiTestDriver();
    Http::fake([KHALTI_INITIATE_URL => Http::response(khaltiTestInitiationResponse())]);

    expect(fn () => $driver->createPayment(
        PaymentRequest::make(Money::npr(999), 'order-low')->returnUrl('https://shop.test/r')
    ))->toThrow(InvalidPaymentRequestException::class);

    $custom = khaltiTestDriver(['min_amount_minor_units' => 5000]);

    expect(fn () => $custom->createPayment(
        PaymentRequest::make(Money::npr(4999), 'order-custom-low')->returnUrl('https://shop.test/r')
    ))->toThrow(InvalidPaymentRequestException::class);

    $invalidRequests = [
        fn () => PaymentRequest::make(Money::npr(2000), 'order-a')->option('amount_breakdown', 'nope'),
        fn () => PaymentRequest::make(Money::npr(2000), 'order-b')->option('product_details', 'nope'),
        fn () => PaymentRequest::make(Money::npr(2000), 'order-c')->option('merchant_fields', 'nope'),
        fn () => PaymentRequest::make(Money::npr(2000), 'order-d')->option('merchant_fields', ['bad_key' => 'x']),
        fn () => PaymentRequest::make(Money::npr(2000), 'order-e')->option('merchant_fields', ['merchant_x' => ['nested']]),
        fn () => PaymentRequest::make(Money::npr(2000), 'order-f'),
        fn () => PaymentRequest::make(Money::npr(0), 'order-g')->returnUrl('https://shop.test/r'),
        fn () => PaymentRequest::make(Money::npr(2000), 'order-h')->returnUrl('not-a-url'),
    ];

    foreach ($invalidRequests as $makeRequest) {
        expect(fn () => $driver->createPayment($makeRequest()))
            ->toThrow(InvalidPaymentRequestException::class);
    }

    Http::assertNothingSent();

    $initiation = $driver->createPayment(
        PaymentRequest::make(Money::npr(1000), 'order-min')->returnUrl('https://shop.test/r')
    );

    expect($initiation->gatewayReference)->toBe('PIDX123');
});

it('verifies a Khalti callback through the lookup API', function (): void {
    $driver = khaltiTestDriver();

    Http::fake([
        KHALTI_LOOKUP_URL => Http::response([
            'pidx' => 'PIDX123',
            'total_amount' => 150050,
            'status' => 'Completed',
            'transaction_id' => 'TXN999',
            'fee' => 0,
            'refunded' => false,
        ]),
    ]);

    $result = $driver->verify(
        Request::create('/callback/khalti', 'GET', [
            'pidx' => 'PIDX123',
            'purchase_order_id' => 'order-kh',
            'status' => 'Completed',
            'transaction_id' => 'TXN999',
        ]),
        Money::npr(1),
    );

    expect($result->status)->toBe(PaymentStatus::Paid)
        ->and($result->isPaid())->toBeTrue()
        ->and($result->amount)->toEqual(Money::npr(150050))
        ->and($result->reference)->toBe('order-kh')
        ->and($result->transactionId)->toBe('TXN999')
        ->and($result->gatewayStatus)->toBe('Completed')
        ->and($result->failureReason)->toBeNull()
        ->and($result->raw['pidx'])->toBe('PIDX123');

    Http::assertSent(function (ClientRequest $request): bool {
        return $request->url() === KHALTI_LOOKUP_URL
            && $request->method() === 'POST'
            && ($request->header('Authorization')[0] ?? null) === 'Key test-secret-key'
            && ($request->data()['pidx'] ?? null) === 'PIDX123';
    });
});

it('rejects Khalti callbacks with a missing pidx before calling the API', function (): void {
    $driver = khaltiTestDriver();
    Http::fake();

    expect(fn () => $driver->verify(Request::create('/callback/khalti', 'GET', [
        'purchase_order_id' => 'order-kh',
    ])))->toThrow(InvalidCallbackException::class);

    expect(fn () => $driver->verify(Request::create('/callback/khalti', 'GET', [
        'pidx' => '',
    ])))->toThrow(InvalidCallbackException::class);

    Http::assertNothingSent();
});

it('looks up Khalti status and maps provider statuses', function (array $body, int $httpStatus, PaymentStatus $expected, ?string $failureReason = null, ?Money $expectedAmount = null): void {
    $driver = khaltiTestDriver();

    Http::fake(['*' => Http::response($body, $httpStatus)]);

    $result = $driver->lookup('PIDX123');

    expect($result->status)->toBe($expected)
        ->and($result->failureReason)->toBe($failureReason)
        ->and($result->amount)->toEqual($expectedAmount);
})->with([
    'completed' => [['pidx' => 'PIDX123', 'total_amount' => 150050, 'status' => 'Completed', 'transaction_id' => 'TXN1'], 200, PaymentStatus::Paid, null, Money::npr(150050)],
    'completed with refunded true' => [['pidx' => 'PIDX123', 'total_amount' => 150050, 'status' => 'Completed', 'transaction_id' => 'TXN1', 'refunded' => true], 200, PaymentStatus::Refunded, null, Money::npr(150050)],
    'completed numeric string amount' => [['pidx' => 'PIDX123', 'total_amount' => '150050', 'status' => 'Completed', 'transaction_id' => 'TXN1'], 200, PaymentStatus::Paid, null, Money::npr(150050)],
    'pending' => [['pidx' => 'PIDX123', 'total_amount' => 150050, 'status' => 'Pending', 'transaction_id' => null], 200, PaymentStatus::Pending, null, Money::npr(150050)],
    'initiated' => [['pidx' => 'PIDX123', 'total_amount' => 150050, 'status' => 'Initiated'], 200, PaymentStatus::Pending, null, Money::npr(150050)],
    'expired http 400' => [['pidx' => 'PIDX123', 'status' => 'Expired'], 400, PaymentStatus::Expired, 'expired', null],
    'user canceled http 400' => [['pidx' => 'PIDX123', 'status' => 'User canceled'], 400, PaymentStatus::Canceled, 'canceled', null],
    'user cancelled http 400' => [['pidx' => 'PIDX123', 'status' => 'user cancelled'], 400, PaymentStatus::Canceled, 'canceled', null],
    'refunded' => [['pidx' => 'PIDX123', 'total_amount' => 150050, 'status' => 'Refunded'], 200, PaymentStatus::Refunded, null, Money::npr(150050)],
    'partially refunded' => [['pidx' => 'PIDX123', 'total_amount' => 150050, 'status' => 'Partially Refunded'], 200, PaymentStatus::PartiallyRefunded, null, Money::npr(150050)],
    'partially refunded lowercase r' => [['pidx' => 'PIDX123', 'total_amount' => 150050, 'status' => 'Partially refunded'], 200, PaymentStatus::PartiallyRefunded, null, Money::npr(150050)],
    'unknown status' => [['pidx' => 'PIDX123', 'total_amount' => 150050, 'status' => 'Something else'], 200, PaymentStatus::Ambiguous, 'ambiguous_status', Money::npr(150050)],
    'missing status' => [['pidx' => 'PIDX123', 'total_amount' => 150050], 200, PaymentStatus::Ambiguous, 'unexpected_response', null],
    'empty status' => [['pidx' => 'PIDX123', 'status' => ''], 200, PaymentStatus::Ambiguous, 'unexpected_response', null],
    'pidx mismatch' => [['pidx' => 'OTHER-PIDX', 'total_amount' => 150050, 'status' => 'Completed'], 200, PaymentStatus::Ambiguous, 'pidx_mismatch', null],
    'not found 404' => [['detail' => 'Not found.'], 404, PaymentStatus::Failed, 'not_found', null],
    'not found 404 non-json' => [[], 404, PaymentStatus::Failed, 'not_found', null],
]);

it('parses Khalti lookup amount and transaction id fields', function (): void {
    $driver = khaltiTestDriver();

    Http::fake([
        KHALTI_LOOKUP_URL => Http::response([
            'pidx' => 'PIDX123',
            'total_amount' => 150050,
            'status' => 'Completed',
            'transaction_id' => 'TXN-ABC',
        ]),
    ]);

    $result = $driver->lookup('PIDX123');

    expect($result->amount)->toEqual(Money::npr(150050))
        ->and($result->transactionId)->toBe('TXN-ABC')
        ->and($result->reference)->toBeNull()
        ->and($result->gatewayStatus)->toBe('Completed')
        ->and($result->raw)->toHaveKey('pidx');

});

it('returns null Khalti lookup amount and transaction id for invalid fields', function (): void {
    $driver = khaltiTestDriver();

    Http::fake([
        KHALTI_LOOKUP_URL => Http::response([
            'status' => 'Completed',
            'total_amount' => 'invalid',
            'transaction_id' => 123,
        ]),
    ]);

    $invalid = $driver->lookup('PIDX123');

    expect($invalid->status)->toBe(PaymentStatus::Paid)
        ->and($invalid->amount)->toBeNull()
        ->and($invalid->transactionId)->toBeNull();
});

it('maps Khalti 404 lookups with a callback reference', function (): void {
    $driver = khaltiTestDriver();

    Http::fake([KHALTI_LOOKUP_URL => Http::response(['detail' => 'Not found.'], 404)]);

    $result = $driver->verify(Request::create('/callback/khalti', 'GET', [
        'pidx' => 'PIDX404',
        'purchase_order_id' => 'order-404',
    ]));

    expect($result->status)->toBe(PaymentStatus::Failed)
        ->and($result->reference)->toBe('order-404')
        ->and($result->transactionId)->toBeNull()
        ->and($result->gatewayStatus)->toBe('not_found')
        ->and($result->failureReason)->toBe('not_found')
        ->and($result->amount)->toBeNull();
});

it('raises VerificationTransportException when the Khalti lookup API fails', function (Closure $fake): void {
    $driver = khaltiTestDriver();
    $fake();

    expect(fn () => $driver->lookup('PIDX123'))->toThrow(VerificationTransportException::class);
})->with([
    'server error' => [fn () => Http::fake(['*' => Http::response([], 500)])],
    'unauthorized' => [fn () => Http::fake(['*' => Http::response(['detail' => 'Invalid token.'], 401)])],
    'malformed body' => [fn () => Http::fake(['*' => Http::response('not-json', 200, ['Content-Type' => 'text/html'])])],
    'connection error' => [fn () => Http::fake(fn () => throw new ConnectionException('down'))],
]);

it('performs Khalti full, partial, and bank refunds with the documented body', function (int $amount, ?string $mobile, array $expectedBody): void {
    $driver = khaltiTestDriver();

    Http::fake([
        'https://dev.khalti.com/api/merchant-transaction/TXN123/refund/' => Http::response([
            'detail' => 'Transaction refund successful.',
        ]),
    ]);

    $refundRequest = RefundRequest::make(Money::npr($amount));

    if ($mobile !== null) {
        $refundRequest = $refundRequest->mobile($mobile);
    }

    $result = $driver->refund('TXN123', $refundRequest);

    expect($result->status)->toBe(RefundStatus::Completed)
        ->and($result->isCompleted())->toBeTrue()
        ->and($result->amount)->toEqual(Money::npr($amount))
        ->and($result->transactionId)->toBe('TXN123')
        ->and($result->gatewayStatus)->toBe('Transaction refund successful.')
        ->and($result->raw['detail'])->toBe('Transaction refund successful.');

    Http::assertSent(function (ClientRequest $request) use ($expectedBody): bool {
        return $request->url() === 'https://dev.khalti.com/api/merchant-transaction/TXN123/refund/'
            && $request->method() === 'POST'
            && ($request->header('Authorization')[0] ?? null) === 'Key test-secret-key'
            && $request->data() === $expectedBody;
    });
})->with([
    'wallet full' => [10000, null, ['amount' => 10000]],
    'wallet partial' => [4000, null, ['amount' => 4000]],
    'bank full' => [10000, '9800000000', ['amount' => 10000, 'mobile' => '9800000000']],
    'bank partial' => [4000, '9800000000', ['amount' => 4000, 'mobile' => '9800000000']],
]);

it('records failed Khalti refund responses', function (array $body, int $status, string $expectedFailureReason): void {
    $driver = khaltiTestDriver();

    Http::fake([
        'https://dev.khalti.com/api/merchant-transaction/TXN123/refund/' => Http::response($body, $status),
    ]);

    $result = $driver->refund('TXN123', RefundRequest::make(Money::npr(4000)));

    expect($result->status)->toBe(RefundStatus::Failed)
        ->and($result->isCompleted())->toBeFalse()
        ->and($result->amount)->toEqual(Money::npr(4000))
        ->and($result->failureReason)->toBe($expectedFailureReason);
})->with([
    'provider detail http 400' => [['detail' => 'Refund window expired.'], 400, 'Refund window expired.'],
    'server error non-json' => [[], 500, 'refund_http_500'],
    'success detail without success word' => [['detail' => 'Refund pending review.'], 200, 'Refund pending review.'],
    'empty detail' => [[], 200, 'refund_http_200'],
    'validation array detail' => [['amount' => ['Invalid amount']], 400, 'refund_http_400'],
]);

it('raises RefundFailedException on Khalti refund transport errors without leaking secrets', function (): void {
    $driver = khaltiTestDriver(['secret_key' => 'super-secret-khalti-key']);
    Http::fake(fn () => throw new ConnectionException('timeout'));

    try {
        $driver->refund('TXN123', RefundRequest::make(Money::npr(4000)));
        $this->fail('Expected RefundFailedException was not thrown.');
    } catch (RefundFailedException $exception) {
        expect($exception->gateway)->toBe('khalti')
            ->and($exception->getMessage())->not->toContain('super-secret-khalti-key');
    }
});

it('derives the Khalti refund URL from the base URL, encodes transaction ids, and allows overrides', function (): void {
    $driver = khaltiTestDriver(['base_url' => 'https://proxy.test:8443/custom/api/v2/']);

    Http::fake([
        'https://proxy.test:8443/api/merchant-transaction/TXN%2F1/refund/' => Http::response([
            'detail' => 'Transaction refund successful.',
        ]),
    ]);

    $result = $driver->refund('TXN/1', RefundRequest::make(Money::npr(1000)));

    expect($result->status)->toBe(RefundStatus::Completed);

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://proxy.test:8443/api/merchant-transaction/TXN%2F1/refund/');

    $override = khaltiTestDriver(['refund_base_url' => 'https://refunds.test/base/']);

    Http::fake([
        'https://refunds.test/base/api/merchant-transaction/TXN2/refund/' => Http::response([
            'detail' => 'Transaction refund successful.',
        ]),
    ]);

    $override->refund('TXN2', RefundRequest::make(Money::npr(1000)));

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://refunds.test/base/api/merchant-transaction/TXN2/refund/');
});

it('validates Khalti configuration and declares capabilities', function (): void {
    expect(fn () => khaltiTestDriver(['secret_key' => '']))->toThrow(DriverNotConfiguredException::class)
        ->and(fn () => khaltiTestDriver(['website_url' => '']))->toThrow(DriverNotConfiguredException::class)
        ->and(fn () => khaltiTestDriver(['environment' => 'staging']))->toThrow(DriverNotConfiguredException::class);

    $driver = khaltiTestDriver();
    $capabilities = $driver->capabilities();

    expect($driver->name())->toBe('khalti')
        ->and($capabilities->refunds)->toBeTrue()
        ->and($capabilities->partialRefunds)->toBeTrue()
        ->and($capabilities->statusLookup)->toBeTrue()
        ->and($capabilities->toArray())->toBe([
            'refunds' => true,
            'partial_refunds' => true,
            'status_lookup' => true,
        ])
        ->and($driver->supports(Capability::REFUNDS))->toBeTrue()
        ->and($driver->supports(Capability::PARTIAL_REFUNDS))->toBeTrue()
        ->and($driver->supports(Capability::STATUS_LOOKUP))->toBeTrue()
        ->and($driver->supports('unknown'))->toBeFalse();
});

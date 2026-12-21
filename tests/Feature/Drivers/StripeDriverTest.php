<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Novasemantics\Payngin\Data\PaymentRequest;
use Novasemantics\Payngin\Data\RefundRequest;
use Novasemantics\Payngin\Drivers\Esewa\EsewaDriver;
use Novasemantics\Payngin\Drivers\Stripe\StripeDriver;
use Novasemantics\Payngin\Enums\InitiationType;
use Novasemantics\Payngin\Enums\PaymentStatus;
use Novasemantics\Payngin\Enums\RefundStatus;
use Novasemantics\Payngin\Exceptions\DriverNotConfiguredException;
use Novasemantics\Payngin\Exceptions\InitiationFailedException;
use Novasemantics\Payngin\Exceptions\InvalidCallbackException;
use Novasemantics\Payngin\Exceptions\InvalidPaymentRequestException;
use Novasemantics\Payngin\Exceptions\RefundFailedException;
use Novasemantics\Payngin\Exceptions\UnsupportedCurrencyException;
use Novasemantics\Payngin\Exceptions\VerificationTransportException;
use Novasemantics\Payngin\Money\Currency;
use Novasemantics\Payngin\Money\Money;
use Novasemantics\Payngin\Support\DriverConfig;

const STRIPE_SESSIONS_URL = 'https://api.stripe.com/v1/checkout/sessions';

const STRIPE_REFUNDS_URL = 'https://api.stripe.com/v1/refunds';

function stripeTestDriver(array $config = []): StripeDriver
{
    return new StripeDriver(new DriverConfig('stripe', array_merge([
        'secret_key' => 'sk_test_secret',
    ], $config)));
}

function stripeSessionResponse(array $overrides = []): array
{
    return array_merge([
        'id' => 'cs_test_123',
        'object' => 'checkout.session',
        'status' => 'complete',
        'payment_status' => 'paid',
        'amount_total' => 150050,
        'currency' => 'usd',
        'client_reference_id' => 'order-1',
        'payment_intent' => 'pi_test_123',
        'url' => 'https://checkout.stripe.com/c/pay/cs_test_123',
        'metadata' => ['reference' => 'order-1'],
    ], $overrides);
}

it('creates a Stripe Checkout Session using REST with the expected form payload and redirect initiation', function (): void {
    $driver = stripeTestDriver();

    Http::fake([
        STRIPE_SESSIONS_URL => Http::response(stripeSessionResponse()),
    ]);

    $initiation = $driver->createPayment(
        PaymentRequest::make(Money::of(150050, Currency::USD), 'order-1')
            ->description('Order #1')
            ->customer('Ram Bahadur', 'ram@example.com', '9800000000')
            ->successUrl('https://shop.test/success')
            ->failureUrl('https://shop.test/cancel')
            ->option('metadata', ['order_id' => '42', 'priority' => true])
    );

    expect($initiation->type)->toBe(InitiationType::Redirect)
        ->and($initiation->url)->toBe('https://checkout.stripe.com/c/pay/cs_test_123')
        ->and($initiation->reference)->toBe('order-1')
        ->and($initiation->gatewayReference)->toBe('cs_test_123')
        ->and($initiation->lookupReference())->toBe('cs_test_123');

    Http::assertSent(function (ClientRequest $request): bool {
        $data = $request->data();

        return $request->url() === STRIPE_SESSIONS_URL
            && $request->method() === 'POST'
            && ($request->header('Authorization')[0] ?? null) === 'Bearer sk_test_secret'
            && str_contains($request->header('Content-Type')[0] ?? '', 'application/x-www-form-urlencoded')
            && ($data['mode'] ?? null) === 'payment'
            && ($data['success_url'] ?? null) === 'https://shop.test/success?session_id={CHECKOUT_SESSION_ID}'
            && ($data['cancel_url'] ?? null) === 'https://shop.test/cancel'
            && ($data['line_items'][0]['price_data']['currency'] ?? null) === 'usd'
            && ($data['line_items'][0]['price_data']['unit_amount'] ?? null) === 150050
            && ($data['line_items'][0]['price_data']['product_data']['name'] ?? null) === 'Order #1'
            && ($data['line_items'][0]['quantity'] ?? null) === 1
            && ($data['client_reference_id'] ?? null) === 'order-1'
            && ($data['customer_email'] ?? null) === 'ram@example.com'
            && ($data['metadata']['reference'] ?? null) === 'order-1'
            && ($data['metadata']['order_id'] ?? null) === '42'
            && ($data['metadata']['priority'] ?? null) === 'true';
    });
});

it('uses the failure URL as both Stripe return URLs when only failureUrl is provided', function (): void {
    $driver = stripeTestDriver();

    Http::fake([STRIPE_SESSIONS_URL => Http::response(stripeSessionResponse())]);

    $driver->createPayment(
        PaymentRequest::make(Money::of(5000, Currency::EUR), 'order-eur')
            ->failureUrl('https://shop.test/cancel?order=1')
    );

    Http::assertSent(function (ClientRequest $request): bool {
        $data = $request->data();

        return ($data['success_url'] ?? null) === 'https://shop.test/cancel?order=1&session_id={CHECKOUT_SESSION_ID}'
            && ($data['cancel_url'] ?? null) === 'https://shop.test/cancel?order=1'
            && ! isset($data['customer_email']);
    });
});

it('does not duplicate an existing Checkout Session placeholder', function (): void {
    $driver = stripeTestDriver();

    Http::fake([STRIPE_SESSIONS_URL => Http::response(stripeSessionResponse())]);

    $driver->createPayment(
        PaymentRequest::make(Money::npr(10000), 'order-npr')
            ->returnUrl('https://shop.test/return?session_id={CHECKOUT_SESSION_ID}')
    );

    Http::assertSent(function (ClientRequest $request): bool {
        $data = $request->data();

        return ($data['success_url'] ?? null) === 'https://shop.test/return?session_id={CHECKOUT_SESSION_ID}'
            && ($data['line_items'][0]['price_data']['currency'] ?? null) === 'npr'
            && ($data['line_items'][0]['price_data']['unit_amount'] ?? null) === 10000;
    });
});

it('supports all configured currencies with Stripe minor-unit amounts', function (Currency $currency, int $amount, string $expectedCurrency): void {
    $driver = stripeTestDriver();

    Http::fake([STRIPE_SESSIONS_URL => Http::response(stripeSessionResponse())]);

    $driver->createPayment(
        PaymentRequest::make(Money::of($amount, $currency), 'order-'.$currency->value)
            ->returnUrl('https://shop.test/return')
    );

    Http::assertSent(function (ClientRequest $request) use ($amount, $expectedCurrency): bool {
        $data = $request->data();

        return ($data['line_items'][0]['price_data']['currency'] ?? null) === $expectedCurrency
            && ($data['line_items'][0]['price_data']['unit_amount'] ?? null) === $amount;
    });
})->with([
    'NPR' => [Currency::NPR, 150050, 'npr'],
    'INR' => [Currency::INR, 150050, 'inr'],
    'USD' => [Currency::USD, 150050, 'usd'],
    'EUR' => [Currency::EUR, 150050, 'eur'],
    'GBP' => [Currency::GBP, 150050, 'gbp'],
    'AUD' => [Currency::AUD, 150050, 'aud'],
    'CAD' => [Currency::CAD, 150050, 'cad'],
    'SGD' => [Currency::SGD, 150050, 'sgd'],
    'AED' => [Currency::AED, 150050, 'aed'],
    'JPY' => [Currency::JPY, 1500, 'jpy'],
]);

it('validates Stripe payment requests, metadata, and configuration', function (): void {
    $driver = stripeTestDriver();
    Http::fake();

    expect(fn () => $driver->createPayment(PaymentRequest::make(Money::of(1000, Currency::USD), 'order-1')))
        ->toThrow(InvalidPaymentRequestException::class)
        ->and(fn () => $driver->createPayment(
            PaymentRequest::make(Money::of(1000, Currency::USD), 'order-1')
                ->returnUrl('https://shop.test/return')
                ->option('metadata', 'not-an-array')
        ))->toThrow(InvalidPaymentRequestException::class)
        ->and(fn () => $driver->createPayment(
            PaymentRequest::make(Money::of(1000, Currency::USD), 'order-1')
                ->returnUrl('https://shop.test/return')
                ->option('metadata', ['bad key' => ['nested']])
        ))->toThrow(InvalidPaymentRequestException::class)
        ->and(fn () => $driver->createPayment(
            PaymentRequest::make(Money::of(1000, Currency::USD), str_repeat('a', 201))
                ->returnUrl('https://shop.test/return')
        ))->toThrow(InvalidPaymentRequestException::class)
        ->and(fn () => $driver->createPayment(
            PaymentRequest::make(Money::of(1000, Currency::USD), 'order-long')
                ->description(str_repeat('b', 251))
                ->returnUrl('https://shop.test/return')
        ))->toThrow(InvalidPaymentRequestException::class)
        ->and(fn () => stripeTestDriver(['secret_key' => '']))
        ->toThrow(DriverNotConfiguredException::class);

    Http::assertNothingSent();
});

it('rejects unsupported currencies for Nepal gateways but accepts them for Stripe', function (): void {
    $stripe = stripeTestDriver();
    Http::fake([STRIPE_SESSIONS_URL => Http::response(stripeSessionResponse())]);

    expect(fn () => $stripe->createPayment(
        PaymentRequest::make(Money::of(1000, Currency::USD), 'order-1')->returnUrl('https://shop.test/r')
    ))->not->toThrow(UnsupportedCurrencyException::class);

    $esewa = new EsewaDriver(new DriverConfig('esewa', [
        'product_code' => 'EPAYTEST',
        'secret_key' => 'secret',
    ]));

    expect(fn () => $esewa->createPayment(
        PaymentRequest::make(Money::of(1000, Currency::USD), 'order-1')->returnUrl('https://shop.test/r')
    ))->toThrow(UnsupportedCurrencyException::class);
});

it('maps Stripe initiation failures safely to InitiationFailedException', function (Closure $fake, string $messageContains): void {
    $driver = stripeTestDriver();
    $fake();

    try {
        $driver->createPayment(
            PaymentRequest::make(Money::of(1000, Currency::USD), 'order-fail')->returnUrl('https://shop.test/r')
        );
        $this->fail('Expected InitiationFailedException was not thrown.');
    } catch (InitiationFailedException $exception) {
        expect($exception->gateway)->toBe('stripe')
            ->and($exception->getMessage())->toContain($messageContains);
    }
})->with([
    'provider error message' => [
        fn () => Http::fake(['*' => Http::response(['error' => ['message' => 'Invalid API Key provided']], 401)]),
        'Invalid API Key provided',
    ],
    'server error' => [
        fn () => Http::fake(['*' => Http::response([], 500)]),
        'HTTP 500',
    ],
    'connection error' => [
        fn () => Http::fake(fn () => throw new ConnectionException('timeout')),
        'Could not reach Stripe.',
    ],
    'missing url' => [
        fn () => Http::fake(['*' => Http::response(['id' => 'cs_only_id'])]),
        'invalid Checkout Session response',
    ],
    'missing id' => [
        fn () => Http::fake(['*' => Http::response(['url' => 'https://checkout.stripe.com/pay'])]),
        'invalid Checkout Session response',
    ],
    'non-json response' => [
        fn () => Http::fake(['*' => Http::response('not-json', 200)]),
        'invalid Checkout Session response',
    ],
]);

it('never includes the Stripe secret key in initiation failure messages', function (): void {
    $driver = stripeTestDriver(['secret_key' => 'sk_test_super_secret_key']);

    Http::fake([
        STRIPE_SESSIONS_URL => Http::response([
            'error' => ['message' => 'Rejected key sk_test_super_secret_key'],
        ], 401),
    ]);

    try {
        $driver->createPayment(
            PaymentRequest::make(Money::of(1000, Currency::USD), 'order-secret')->returnUrl('https://shop.test/r')
        );
        $this->fail('Expected InitiationFailedException was not thrown.');
    } catch (InitiationFailedException $exception) {
        expect($exception->getMessage())
            ->toContain('Rejected key')
            ->not->toContain('sk_test_super_secret_key');
    }
});

it('verifies Stripe Checkout returns by retrieving the Checkout Session server-side', function (): void {
    $driver = stripeTestDriver();

    Http::fake([
        STRIPE_SESSIONS_URL.'/cs_test_123' => Http::response(stripeSessionResponse()),
    ]);

    $result = $driver->verify(Request::create('/callback/stripe', 'GET', [
        'session_id' => 'cs_test_123',
    ]));

    expect($result->status)->toBe(PaymentStatus::Paid)
        ->and($result->isPaid())->toBeTrue()
        ->and($result->amount)->toEqual(Money::of(150050, Currency::USD))
        ->and($result->reference)->toBe('order-1')
        ->and($result->transactionId)->toBe('pi_test_123')
        ->and($result->gatewayStatus)->toBe('paid')
        ->and($result->failureReason)->toBeNull()
        ->and($result->raw['id'])->toBe('cs_test_123');

    Http::assertSent(function (ClientRequest $request): bool {
        return $request->url() === STRIPE_SESSIONS_URL.'/cs_test_123'
            && $request->method() === 'GET'
            && ($request->header('Authorization')[0] ?? null) === 'Bearer sk_test_secret';
    });
});

it('accepts a Stripe session id from a route parameter and rejects missing ids', function (): void {
    $driver = stripeTestDriver();
    Http::fake([STRIPE_SESSIONS_URL.'/cs_route' => Http::response(stripeSessionResponse(['id' => 'cs_route']))]);

    $routeRequest = Request::create('/callback/stripe', 'GET');
    $routeRequest->setRouteResolver(fn () => new class
    {
        public function parameter(string $key): ?string
        {
            return $key === 'session_id' ? 'cs_route' : null;
        }
    });

    expect($driver->verify($routeRequest)->status)->toBe(PaymentStatus::Paid);

    Http::fake();

    expect(fn () => $driver->verify(Request::create('/callback/stripe', 'GET')))
        ->toThrow(InvalidCallbackException::class)
        ->and(fn () => $driver->verify(Request::create('/callback/stripe', 'GET', ['session_id' => ''])))
        ->toThrow(InvalidCallbackException::class)
        ->and(fn () => $driver->lookup(''))
        ->toThrow(InvalidPaymentRequestException::class);

    Http::assertNothingSent();
});

it('maps Stripe Checkout Session lookup statuses', function (array $session, PaymentStatus $expected, ?string $failureReason, ?Money $expectedAmount = null): void {
    $driver = stripeTestDriver();

    Http::fake([STRIPE_SESSIONS_URL.'/cs_lookup' => Http::response(array_merge(['id' => 'cs_lookup'], $session))]);

    $result = $driver->lookup('cs_lookup');

    expect($result->status)->toBe($expected)
        ->and($result->failureReason)->toBe($failureReason)
        ->and($result->amount)->toEqual($expectedAmount);
})->with([
    'paid complete' => [['status' => 'complete', 'payment_status' => 'paid', 'amount_total' => 1000, 'currency' => 'usd'], PaymentStatus::Paid, null, Money::of(1000, Currency::USD)],
    'no payment required' => [['status' => 'complete', 'payment_status' => 'no_payment_required', 'amount_total' => 1000, 'currency' => 'gbp'], PaymentStatus::Paid, null, Money::of(1000, Currency::GBP)],
    'open session' => [['status' => 'open', 'payment_status' => 'unpaid', 'amount_total' => 1000, 'currency' => 'eur'], PaymentStatus::Pending, null, Money::of(1000, Currency::EUR)],
    'expired session' => [['status' => 'expired', 'payment_status' => 'unpaid', 'amount_total' => 1000, 'currency' => 'inr'], PaymentStatus::Expired, 'expired', Money::of(1000, Currency::INR)],
    'complete but unpaid' => [['status' => 'complete', 'payment_status' => 'unpaid', 'amount_total' => 1000, 'currency' => 'jpy'], PaymentStatus::Ambiguous, 'unpaid', Money::of(1000, Currency::JPY)],
    'unknown status' => [['status' => 'weird', 'payment_status' => 'weird', 'amount_total' => 1000, 'currency' => 'usd'], PaymentStatus::Ambiguous, 'ambiguous_status', Money::of(1000, Currency::USD)],
    'missing statuses' => [['amount_total' => 1000, 'currency' => 'usd'], PaymentStatus::Ambiguous, 'unexpected_response', Money::of(1000, Currency::USD)],
    'unknown currency amount' => [['status' => 'complete', 'payment_status' => 'paid', 'amount_total' => 1000, 'currency' => 'zzz'], PaymentStatus::Paid, null, null],
    'invalid amount' => [['status' => 'complete', 'payment_status' => 'paid', 'amount_total' => 'bad', 'currency' => 'usd'], PaymentStatus::Paid, null, null],
    'numeric string amount' => [['status' => 'complete', 'payment_status' => 'paid', 'amount_total' => '1000', 'currency' => 'usd'], PaymentStatus::Paid, null, Money::of(1000, Currency::USD)],
]);

it('extracts payment intent ids from expanded or string Stripe session fields and metadata references', function (): void {
    $driver = stripeTestDriver();

    Http::fake([
        STRIPE_SESSIONS_URL.'/cs_expanded' => Http::response(stripeSessionResponse([
            'id' => 'cs_expanded',
            'client_reference_id' => null,
            'metadata' => ['reference' => 'order-meta'],
            'payment_intent' => ['id' => 'pi_expanded'],
        ])),
    ]);

    $result = $driver->lookup('cs_expanded');

    expect($result->reference)->toBe('order-meta')
        ->and($result->transactionId)->toBe('pi_expanded');
});

it('maps missing Stripe Checkout Sessions to Failed not_found and other failures to VerificationTransportException', function (): void {
    $driver = stripeTestDriver();

    Http::fake([
        STRIPE_SESSIONS_URL.'/cs_missing' => Http::response(['error' => ['message' => 'No such checkout.session']], 404),
    ]);

    $missing = $driver->lookup('cs_missing');

    expect($missing->status)->toBe(PaymentStatus::Failed)
        ->and($missing->failureReason)->toBe('not_found')
        ->and($missing->gatewayStatus)->toBe('not_found')
        ->and($missing->amount)->toBeNull()
        ->and($missing->transactionId)->toBeNull();
});

it('raises VerificationTransportException when Stripe session lookup fails', function (Closure $fake): void {
    $driver = stripeTestDriver();
    $fake();

    expect(fn () => $driver->lookup('cs_123'))->toThrow(VerificationTransportException::class);
})->with([
    'unauthorized' => [fn () => Http::fake(['*' => Http::response(['error' => ['message' => 'Invalid API Key']], 401)])],
    'server error' => [fn () => Http::fake(['*' => Http::response([], 500)])],
    'malformed response' => [fn () => Http::fake(['*' => Http::response('not-json', 200)])],
    'connection error' => [fn () => Http::fake(fn () => throw new ConnectionException('down'))],
]);

it('refunds Stripe payments through the REST refunds endpoint', function (int $amount, array $expectedBody): void {
    $driver = stripeTestDriver();

    Http::fake([
        STRIPE_REFUNDS_URL => Http::response([
            'id' => 're_test_123',
            'object' => 'refund',
            'status' => 'succeeded',
            'amount' => $amount,
            'currency' => 'usd',
            'payment_intent' => 'pi_test_123',
        ]),
    ]);

    $result = $driver->refund('pi_test_123', RefundRequest::make(Money::of($amount, Currency::USD))->reason('Customer request'));

    expect($result->status)->toBe(RefundStatus::Completed)
        ->and($result->isCompleted())->toBeTrue()
        ->and($result->amount)->toEqual(Money::of($amount, Currency::USD))
        ->and($result->transactionId)->toBe('pi_test_123')
        ->and($result->gatewayStatus)->toBe('succeeded')
        ->and($result->raw['id'])->toBe('re_test_123');

    Http::assertSent(function (ClientRequest $request) use ($expectedBody): bool {
        return $request->url() === STRIPE_REFUNDS_URL
            && $request->method() === 'POST'
            && ($request->header('Authorization')[0] ?? null) === 'Bearer sk_test_secret'
            && $request->data() === $expectedBody;
    });
})->with([
    'full refund' => [150050, ['payment_intent' => 'pi_test_123', 'amount' => 150050]],
    'partial refund' => [5000, ['payment_intent' => 'pi_test_123', 'amount' => 5000]],
]);

it('records failed Stripe refund responses and rejects unsupported refund options', function (array $body, int $status, string $expectedFailureReason): void {
    $driver = stripeTestDriver();

    Http::fake([
        STRIPE_REFUNDS_URL => Http::response($body, $status),
    ]);

    $result = $driver->refund('pi_test_123', RefundRequest::make(Money::of(5000, Currency::USD)));

    expect($result->status)->toBe(RefundStatus::Failed)
        ->and($result->isCompleted())->toBeFalse()
        ->and($result->failureReason)->toBe($expectedFailureReason);

    Http::fake();

    expect(fn () => $driver->refund('', RefundRequest::make(Money::of(100, Currency::USD))))
        ->toThrow(InvalidPaymentRequestException::class)
        ->and(fn () => $driver->refund('pi_test_123', RefundRequest::make(Money::of(100, Currency::USD))->mobile('9800000000')))
        ->toThrow(InvalidPaymentRequestException::class);

    Http::assertNothingSent();
})->with([
    'provider error' => [['error' => ['message' => 'Refund amount exceeds payment']], 400, 'Refund amount exceeds payment'],
    'failed status' => [['id' => 're_1', 'status' => 'failed', 'amount' => 500, 'currency' => 'usd'], 200, 'refund_failed'],
    'pending status' => [['id' => 're_1', 'status' => 'pending', 'amount' => 500, 'currency' => 'usd'], 200, 'refund_pending'],
    'server error non-json' => [[], 500, 'refund_http_500'],
    'empty success body' => [[], 200, 'refund_http_200'],
]);

it('raises RefundFailedException on Stripe refund transport errors without leaking secrets', function (): void {
    $driver = stripeTestDriver(['secret_key' => 'sk_test_refund_secret']);
    Http::fake(fn () => throw new ConnectionException('timeout'));

    try {
        $driver->refund('pi_test_123', RefundRequest::make(Money::of(5000, Currency::USD)));
        $this->fail('Expected RefundFailedException was not thrown.');
    } catch (RefundFailedException $exception) {
        expect($exception->gateway)->toBe('stripe')
            ->and($exception->getMessage())->not->toContain('sk_test_refund_secret');
    }
});

it('uses custom Stripe base URLs and configures capabilities', function (): void {
    $driver = stripeTestDriver(['base_url' => 'https://stripe-proxy.test/v1/']);

    Http::fake([
        'https://stripe-proxy.test/v1/checkout/sessions' => Http::response(stripeSessionResponse()),
    ]);

    $driver->createPayment(
        PaymentRequest::make(Money::of(1000, Currency::USD), 'order-proxy')->returnUrl('https://shop.test/r')
    );

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://stripe-proxy.test/v1/checkout/sessions');

    $capabilities = $driver->capabilities();

    expect($driver->name())->toBe('stripe')
        ->and($capabilities->refunds)->toBeTrue()
        ->and($capabilities->partialRefunds)->toBeTrue()
        ->and($capabilities->statusLookup)->toBeTrue();
});

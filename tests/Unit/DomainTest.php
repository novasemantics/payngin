<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Novasemantics\Payngin\Data\Capabilities;
use Novasemantics\Payngin\Data\Customer;
use Novasemantics\Payngin\Data\Initiation;
use Novasemantics\Payngin\Data\PaymentRequest;
use Novasemantics\Payngin\Data\PaymentResult;
use Novasemantics\Payngin\Data\RefundRequest;
use Novasemantics\Payngin\Data\RefundResult;
use Novasemantics\Payngin\Enums\InitiationType;
use Novasemantics\Payngin\Enums\PaymentStatus;
use Novasemantics\Payngin\Enums\RefundStatus;
use Novasemantics\Payngin\Exceptions\DriverNotConfiguredException;
use Novasemantics\Payngin\Exceptions\DriverNotFoundException;
use Novasemantics\Payngin\Exceptions\InitiationFailedException;
use Novasemantics\Payngin\Exceptions\InvalidCallbackException;
use Novasemantics\Payngin\Exceptions\InvalidPaymentRequestException;
use Novasemantics\Payngin\Exceptions\InvalidSignatureException;
use Novasemantics\Payngin\Exceptions\PaynginException;
use Novasemantics\Payngin\Exceptions\RefundException;
use Novasemantics\Payngin\Exceptions\RefundFailedException;
use Novasemantics\Payngin\Exceptions\RefundNotSupportedException;
use Novasemantics\Payngin\Exceptions\UnsupportedCapabilityException;
use Novasemantics\Payngin\Exceptions\VerificationTransportException;
use Novasemantics\Payngin\Money\Currency;
use Novasemantics\Payngin\Money\Money;
use Novasemantics\Payngin\Support\Capability;
use Novasemantics\Payngin\Support\NepalTime;
use Symfony\Component\HttpFoundation\Response;

it('builds customers and omits nulls from array form', function (): void {
    $empty = Customer::make();

    expect($empty->name)->toBeNull()
        ->and($empty->email)->toBeNull()
        ->and($empty->phone)->toBeNull()
        ->and($empty->toArray())->toBe([])
        ->and(Customer::make('Ram')->toArray())->toBe(['name' => 'Ram'])
        ->and(Customer::make(null, 'ram@example.com')->toArray())->toBe(['email' => 'ram@example.com'])
        ->and(Customer::make(null, null, '9800000000')->toArray())->toBe(['phone' => '9800000000'])
        ->and(Customer::make('Ram', 'ram@example.com', '9800000000')->toArray())->toBe([
            'name' => 'Ram',
            'email' => 'ram@example.com',
            'phone' => '9800000000',
        ]);
});

it('builds payment requests immutably', function (): void {
    $original = PaymentRequest::make(Money::npr(150000), 'order-123');

    expect($original->amount->amount())->toBe(150000)
        ->and($original->reference)->toBe('order-123')
        ->and($original->description)->toBeNull()
        ->and($original->customer)->toBeNull()
        ->and($original->successUrl)->toBeNull()
        ->and($original->failureUrl)->toBeNull()
        ->and($original->options)->toBe([]);

    $full = $original
        ->description('Order #123')
        ->customer('Ram Bahadur', 'ram@example.com', '9800000000')
        ->successUrl('https://example.com/success')
        ->failureUrl('https://example.com/failure')
        ->option('remarks2', 'Extra')
        ->option('flash', true);

    expect($original->description)->toBeNull()
        ->and($full->amount)->toBe($original->amount)
        ->and($full->reference)->toBe('order-123')
        ->and($full->description)->toBe('Order #123')
        ->and($full->customer?->name)->toBe('Ram Bahadur')
        ->and($full->customer?->email)->toBe('ram@example.com')
        ->and($full->customer?->phone)->toBe('9800000000')
        ->and($full->successUrl)->toBe('https://example.com/success')
        ->and($full->failureUrl)->toBe('https://example.com/failure')
        ->and($full->options)->toBe(['remarks2' => 'Extra', 'flash' => true]);

    $replaced = $full->options(['remarks2' => 'Replaced']);
    $single = $full->option('remarks2', 'Updated');

    expect($full->options)->toBe(['remarks2' => 'Extra', 'flash' => true])
        ->and($replaced->options)->toBe(['remarks2' => 'Replaced'])
        ->and($single->options)->toBe(['remarks2' => 'Updated', 'flash' => true])
        ->and($replaced->description)->toBe('Order #123');
});

it('sets both return urls with returnUrl', function (): void {
    $original = PaymentRequest::make(Money::npr(1000), 'order-1');
    $withReturn = $original->returnUrl('https://shop.test/payments/callback');

    expect($original->successUrl)->toBeNull()
        ->and($original->failureUrl)->toBeNull()
        ->and($withReturn->successUrl)->toBe('https://shop.test/payments/callback')
        ->and($withReturn->failureUrl)->toBe('https://shop.test/payments/callback');
});

it('attaches customers to payment requests', function (): void {
    $request = PaymentRequest::make(Money::npr(1000), 'order-1');
    $customer = Customer::make('Sita', 'sita@example.com');

    $attached = $request->withCustomer($customer);

    expect($request->customer)->toBeNull()
        ->and($attached->customer)->toBe($customer);
});

it('accepts http and https urls on payment requests', function (): void {
    $request = PaymentRequest::make(Money::npr(1000), 'order-1')
        ->successUrl('http://example.com/success')
        ->failureUrl('https://example.com/failure');

    expect($request->successUrl)->toBe('http://example.com/success')
        ->and($request->failureUrl)->toBe('https://example.com/failure');
});

it('validates payment requests', function (Closure $make): void {
    $make();
})->with([
    'zero amount' => [fn () => PaymentRequest::make(Money::npr(0), 'order-1')],
    'empty reference' => [fn () => PaymentRequest::make(Money::npr(100), '')],
    'whitespace reference' => [fn () => PaymentRequest::make(Money::npr(100), '   ')],
    'invalid success url' => [fn () => PaymentRequest::make(Money::npr(100), 'order-1')->successUrl('not-a-url')],
    'non-http success url' => [fn () => PaymentRequest::make(Money::npr(100), 'order-1')->successUrl('ftp://example.com')],
    'relative failure url' => [fn () => PaymentRequest::make(Money::npr(100), 'order-1')->failureUrl('/failure')],
    'javascript return url' => [fn () => PaymentRequest::make(Money::npr(100), 'order-1')->returnUrl('javascript:alert(1)')],
])->throws(InvalidPaymentRequestException::class);

it('builds redirect initiations', function (): void {
    $initiation = Initiation::redirect('https://pay.example.com/checkout', 'order-1', 'gw-ref');

    expect($initiation->type)->toBe(InitiationType::Redirect)
        ->and($initiation->reference)->toBe('order-1')
        ->and($initiation->gatewayReference)->toBe('gw-ref')
        ->and($initiation->url)->toBe('https://pay.example.com/checkout')
        ->and($initiation->fields)->toBe([])
        ->and($initiation->lookupReference())->toBe('gw-ref')
        ->and($initiation->toArray())->toBe([
            'type' => 'redirect',
            'reference' => 'order-1',
            'gateway_reference' => 'gw-ref',
            'url' => 'https://pay.example.com/checkout',
        ])
        ->and($initiation->jsonSerialize())->toBe($initiation->toArray())
        ->and(json_decode((string) json_encode($initiation), true))->toBe($initiation->toArray());

    $plain = Initiation::redirect('https://pay.example.com/checkout', 'order-2');

    expect($plain->lookupReference())->toBe('order-2')
        ->and($plain->gatewayReference)->toBeNull()
        ->and($plain->toArray())->toBe([
            'type' => 'redirect',
            'reference' => 'order-2',
            'url' => 'https://pay.example.com/checkout',
        ])
        ->and(array_key_exists('gateway_reference', $plain->toArray()))->toBeFalse();
});

it('builds form post initiations', function (): void {
    $initiation = Initiation::formPost('https://gateway.example.com/form', [
        'amount' => '100.00',
        'signature' => 'abc',
    ], 'order-1');

    expect($initiation->type)->toBe(InitiationType::FormPost)
        ->and($initiation->reference)->toBe('order-1')
        ->and($initiation->gatewayReference)->toBeNull()
        ->and($initiation->url)->toBe('https://gateway.example.com/form')
        ->and($initiation->fields)->toBe(['amount' => '100.00', 'signature' => 'abc'])
        ->and($initiation->lookupReference())->toBe('order-1')
        ->and($initiation->toArray())->toBe([
            'type' => 'form_post',
            'reference' => 'order-1',
            'url' => 'https://gateway.example.com/form',
            'fields' => ['amount' => '100.00', 'signature' => 'abc'],
        ])
        ->and(json_decode((string) json_encode($initiation), true))->toBe($initiation->toArray());
});

it('renders json responses for initiation requests that expect json', function (): void {
    $request = Request::create('/pay', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);

    $redirect = Initiation::redirect('https://pay.example.com/checkout', 'order-1', 'gw-ref');
    $redirectResponse = $redirect->toResponse($request);

    expect($redirectResponse)->toBeInstanceOf(Response::class)
        ->and($redirectResponse->getStatusCode())->toBe(200)
        ->and(json_decode((string) $redirectResponse->getContent(), true))->toBe($redirect->toArray());

    $form = Initiation::formPost('https://gateway.example.com/form', ['amount' => '100.00'], 'order-2');
    $formResponse = $form->toResponse($request);

    expect($formResponse)->toBeInstanceOf(Response::class)
        ->and($formResponse->getStatusCode())->toBe(200)
        ->and(json_decode((string) $formResponse->getContent(), true))->toBe($form->toArray());
});

it('renders redirects for web initiation requests', function (): void {
    $response = Initiation::redirect('https://pay.example.com/checkout', 'order-1')
        ->toResponse(Request::create('/pay', 'GET'));

    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toBe('https://pay.example.com/checkout');
});

it('renders an auto-submitting form for form post initiations', function (): void {
    $response = Initiation::formPost('https://gateway.example.com/form', [
        'amount' => '100.00',
        'transaction_uuid' => 'ABC123',
    ], 'order-1')->toResponse(Request::create('/pay', 'GET'));

    $html = (string) $response->getContent();

    expect($response->getStatusCode())->toBe(200)
        ->and($html)->toContain('action="https://gateway.example.com/form"')
        ->and($html)->toContain('name="amount" value="100.00"')
        ->and($html)->toContain('name="transaction_uuid" value="ABC123"')
        ->and($html)->toContain("document.getElementById('payngin-form').submit()");
});

it('escapes form-post field values', function (): void {
    $response = Initiation::formPost('https://gateway.example.com/form', [
        'remarks' => '"><script>alert(1)</script>',
        'name' => "O'Brien & Sons",
    ], 'order-1')->toResponse(Request::create('/pay', 'GET'));

    $html = (string) $response->getContent();

    expect($html)->not->toContain('<script>alert(1)</script>')
        ->and($html)->not->toContain('"><script>')
        ->and($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->and($html)->toContain('O&#039;Brien &amp; Sons');
});

it('constructs payment results', function (): void {
    $default = new PaymentResult(PaymentStatus::Pending);

    expect($default->status)->toBe(PaymentStatus::Pending)
        ->and($default->amount)->toBeNull()
        ->and($default->reference)->toBeNull()
        ->and($default->transactionId)->toBeNull()
        ->and($default->gatewayStatus)->toBeNull()
        ->and($default->raw)->toBe([])
        ->and($default->failureReason)->toBeNull()
        ->and($default->isPaid())->toBeFalse();

    $paid = new PaymentResult(
        status: PaymentStatus::Paid,
        amount: Money::npr(150050),
        reference: 'order-1',
        transactionId: 'txn-1',
        gatewayStatus: 'COMPLETE',
        raw: ['status' => 'COMPLETE'],
    );

    expect($paid->isPaid())->toBeTrue()
        ->and($paid->amount?->amount())->toBe(150050)
        ->and($paid->reference)->toBe('order-1')
        ->and($paid->transactionId)->toBe('txn-1')
        ->and($paid->gatewayStatus)->toBe('COMPLETE')
        ->and($paid->raw)->toBe(['status' => 'COMPLETE'])
        ->and($paid->failureReason)->toBeNull();

    $failed = new PaymentResult(
        status: PaymentStatus::Failed,
        failureReason: 'declined',
    );

    expect($failed->isPaid())->toBeFalse()
        ->and($failed->failureReason)->toBe('declined');
});

it('builds refund requests immutably', function (): void {
    $base = RefundRequest::make(Money::npr(5000));

    expect($base->amount->amount())->toBe(5000)
        ->and($base->reason)->toBeNull()
        ->and($base->mobile)->toBeNull();

    $withReason = $base->reason('Damaged item');
    $full = $withReason->mobile('9800000000');

    expect($base->reason)->toBeNull()
        ->and($base->mobile)->toBeNull()
        ->and($withReason->reason)->toBe('Damaged item')
        ->and($withReason->mobile)->toBeNull()
        ->and($withReason->amount)->toBe($base->amount)
        ->and($full->reason)->toBe('Damaged item')
        ->and($full->mobile)->toBe('9800000000')
        ->and($full->amount->amount())->toBe(5000);
});

it('validates refund request amounts', function (): void {
    RefundRequest::make(Money::npr(0));
})->throws(InvalidArgumentException::class);

it('constructs refund results', function (): void {
    $default = new RefundResult(RefundStatus::Completed);

    expect($default->status)->toBe(RefundStatus::Completed)
        ->and($default->amount)->toBeNull()
        ->and($default->transactionId)->toBeNull()
        ->and($default->gatewayStatus)->toBeNull()
        ->and($default->raw)->toBe([])
        ->and($default->failureReason)->toBeNull()
        ->and($default->isCompleted())->toBeTrue();

    $failed = new RefundResult(
        status: RefundStatus::Failed,
        amount: Money::npr(5000),
        transactionId: 'txn-1',
        gatewayStatus: 'failed',
        raw: ['code' => 400],
        failureReason: 'refund_http_400',
    );

    expect($failed->isCompleted())->toBeFalse()
        ->and($failed->amount?->amount())->toBe(5000)
        ->and($failed->transactionId)->toBe('txn-1')
        ->and($failed->gatewayStatus)->toBe('failed')
        ->and($failed->raw)->toBe(['code' => 400])
        ->and($failed->failureReason)->toBe('refund_http_400');
});

it('exposes capabilities using support constants', function (): void {
    expect(Capability::REFUNDS)->toBe('refunds')
        ->and(Capability::PARTIAL_REFUNDS)->toBe('partial_refunds')
        ->and(Capability::STATUS_LOOKUP)->toBe('status_lookup');

    $default = new Capabilities;

    expect($default->refunds)->toBeFalse()
        ->and($default->partialRefunds)->toBeFalse()
        ->and($default->statusLookup)->toBeTrue()
        ->and($default->supports(Capability::REFUNDS))->toBeFalse()
        ->and($default->supports(Capability::PARTIAL_REFUNDS))->toBeFalse()
        ->and($default->supports(Capability::STATUS_LOOKUP))->toBeTrue()
        ->and($default->supports('unknown'))->toBeFalse()
        ->and($default->supports('webhooks'))->toBeFalse()
        ->and($default->toArray())->toBe([
            'refunds' => false,
            'partial_refunds' => false,
            'status_lookup' => true,
        ]);

    $full = new Capabilities(refunds: true, partialRefunds: true, statusLookup: false);

    expect($full->supports(Capability::REFUNDS))->toBeTrue()
        ->and($full->supports(Capability::PARTIAL_REFUNDS))->toBeTrue()
        ->and($full->supports(Capability::STATUS_LOOKUP))->toBeFalse()
        ->and($full->toArray())->toBe([
            'refunds' => true,
            'partial_refunds' => true,
            'status_lookup' => false,
        ]);
});

it('maps payment status enum values', function (): void {
    expect(array_map(
        static fn (PaymentStatus $status): string => $status->value,
        PaymentStatus::cases(),
    ))->toBe([
        'pending',
        'paid',
        'failed',
        'canceled',
        'expired',
        'ambiguous',
        'partially_refunded',
        'refunded',
    ]);
});

it('classifies payment statuses', function (PaymentStatus $status, bool $paid, bool $pending, bool $failure, bool $refunded): void {
    expect($status->isPaid())->toBe($paid)
        ->and($status->isPending())->toBe($pending)
        ->and($status->isFailure())->toBe($failure)
        ->and($status->isRefunded())->toBe($refunded);
})->with([
    'pending' => [PaymentStatus::Pending, false, true, false, false],
    'paid' => [PaymentStatus::Paid, true, false, false, false],
    'failed' => [PaymentStatus::Failed, false, false, true, false],
    'canceled' => [PaymentStatus::Canceled, false, false, true, false],
    'expired' => [PaymentStatus::Expired, false, false, true, false],
    'ambiguous' => [PaymentStatus::Ambiguous, false, true, false, false],
    'partially refunded' => [PaymentStatus::PartiallyRefunded, false, false, false, true],
    'refunded' => [PaymentStatus::Refunded, false, false, false, true],
]);

it('only exposes redirect and form post initiation types', function (): void {
    expect(array_map(
        static fn (InitiationType $type): string => $type->value,
        InitiationType::cases(),
    ))->toBe(['redirect', 'form_post'])
        ->and(InitiationType::Redirect->value)->toBe('redirect')
        ->and(InitiationType::FormPost->value)->toBe('form_post');
});

it('only exposes completed and failed refund statuses', function (): void {
    expect(array_map(
        static fn (RefundStatus $status): string => $status->value,
        RefundStatus::cases(),
    ))->toBe(['completed', 'failed'])
        ->and(RefundStatus::Completed->isCompleted())->toBeTrue()
        ->and(RefundStatus::Failed->isCompleted())->toBeFalse();
});

it('creates exception messages with context', function (): void {
    expect(is_subclass_of(PaynginException::class, RuntimeException::class))->toBeTrue()
        ->and(DriverNotFoundException::forDriver('unknown'))->toBeInstanceOf(PaynginException::class)
        ->and((new DriverNotFoundException('unknown'))->driver)->toBe('unknown')
        ->and(DriverNotFoundException::forDriver('unknown')->getMessage())->toContain('unknown');

    $notConfigured = new DriverNotConfiguredException('khalti', ['secret_key', 'website_url']);

    expect($notConfigured->driver)->toBe('khalti')
        ->and($notConfigured->missingKeys)->toBe(['secret_key', 'website_url'])
        ->and($notConfigured->getMessage())->toContain('khalti')
        ->toContain('secret_key, website_url');

    expect(UnsupportedCapabilityException::forGateway('esewa', 'refunds')->getMessage())
        ->toContain('esewa')
        ->toContain('refunds')
        ->and(InvalidCallbackException::because('bad payload')->getMessage())->toContain('bad payload')
        ->and(InvalidSignatureException::forGateway('esewa'))->toBeInstanceOf(InvalidCallbackException::class)
        ->and(InvalidSignatureException::forGateway('esewa'))->toBeInstanceOf(PaynginException::class)
        ->and(InvalidPaymentRequestException::because('bad'))->toBeInstanceOf(PaynginException::class)
        ->and(InvalidPaymentRequestException::forField('amount', 'nope')->getMessage())
        ->toContain('amount')
        ->toContain('nope')
        ->and(InitiationFailedException::dueTo('khalti', 'timeout'))->toBeInstanceOf(PaynginException::class)
        ->and(InitiationFailedException::dueTo('khalti', 'timeout')->gateway)->toBe('khalti')
        ->and(VerificationTransportException::forGateway('esewa', 'timeout'))->toBeInstanceOf(PaynginException::class)
        ->and(VerificationTransportException::forGateway('esewa', 'timeout')->gateway)->toBe('esewa')
        ->and(RefundNotSupportedException::forGateway('fonepay'))->toBeInstanceOf(PaynginException::class)
        ->and(RefundNotSupportedException::forGateway('fonepay')->gateway)->toBe('fonepay')
        ->and(RefundFailedException::dueTo('khalti', 'failed'))->toBeInstanceOf(RefundException::class)
        ->and(RefundFailedException::dueTo('khalti', 'failed')->gateway)->toBe('khalti');
});

it('returns the current time in Nepal', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-20 12:00:00', 'UTC'));

    try {
        expect(NepalTime::TIMEZONE)->toBe('Asia/Kathmandu')
            ->and(NepalTime::now()->timezoneName)->toBe('Asia/Kathmandu')
            ->and(NepalTime::now()->format('Y-m-d H:i'))->toBe('2026-12-20 17:45');
    } finally {
        CarbonImmutable::setTestNow();
    }
});

it('keeps currency and unsupported capability exceptions accessible', function (): void {
    expect(class_exists('Novasemantics\\Payngin\\Exceptions\\UnsupportedCurrencyException'))->toBeTrue()
        ->and(Currency::NPR->value)->toBe('NPR');
});

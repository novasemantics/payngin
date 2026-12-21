<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Tests\Fakes;

use Illuminate\Http\Request;
use Novasemantics\Payngin\Contracts\Gateway;
use Novasemantics\Payngin\Data\Capabilities;
use Novasemantics\Payngin\Data\Initiation;
use Novasemantics\Payngin\Data\PaymentRequest;
use Novasemantics\Payngin\Data\PaymentResult;
use Novasemantics\Payngin\Enums\PaymentStatus;
use Novasemantics\Payngin\Money\Money;

final class FakeGateway implements Gateway
{
    private readonly Capabilities $resolvedCapabilities;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly string $name = 'fake',
        ?Capabilities $capabilities = null,
        public readonly array $config = [],
        public readonly mixed $container = null,
    ) {
        $this->resolvedCapabilities = $capabilities ?? new Capabilities;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function capabilities(): Capabilities
    {
        return $this->resolvedCapabilities;
    }

    public function supports(string $capability): bool
    {
        return $this->capabilities()->supports($capability);
    }

    public function createPayment(PaymentRequest $request): Initiation
    {
        return Initiation::redirect('https://example.com/pay', $request->reference);
    }

    public function verify(Request $request, ?Money $amount = null): PaymentResult
    {
        $reference = $request->input('reference');

        return new PaymentResult(
            status: PaymentStatus::Pending,
            amount: $amount,
            reference: is_string($reference) ? $reference : null,
        );
    }

    public function lookup(string $id, ?Money $amount = null): PaymentResult
    {
        return new PaymentResult(
            status: PaymentStatus::Pending,
            amount: $amount,
            reference: $id,
        );
    }
}

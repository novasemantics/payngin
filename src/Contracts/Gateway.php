<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Contracts;

use Illuminate\Http\Request;
use Novasemantics\Payngin\Data\Capabilities;
use Novasemantics\Payngin\Data\Initiation;
use Novasemantics\Payngin\Data\PaymentRequest;
use Novasemantics\Payngin\Data\PaymentResult;
use Novasemantics\Payngin\Money\Money;

interface Gateway
{
    public function name(): string;

    public function capabilities(): Capabilities;

    public function supports(string $capability): bool;

    public function createPayment(PaymentRequest $request): Initiation;

    public function verify(Request $request, ?Money $amount = null): PaymentResult;

    public function lookup(string $referenceId, Money $amount): PaymentResult;
}

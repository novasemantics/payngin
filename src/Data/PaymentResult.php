<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Data;

use Novasemantics\Payngin\Enums\PaymentStatus;
use Novasemantics\Payngin\Money\Money;

final readonly class PaymentResult
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public PaymentStatus $status,
        public ?Money $amount = null,
        public ?string $referenceId = null,
        public ?string $transactionId = null,
        public ?string $gatewayStatus = null,
        public array $raw = [],
        public ?string $failureReason = null,
    ) {}

    public function isPaid(): bool
    {
        return $this->status->isPaid();
    }
}

<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Data;

use Novasemantics\Payngin\Enums\RefundStatus;
use Novasemantics\Payngin\Money\Money;

final readonly class RefundResult
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public RefundStatus $status,
        public ?Money $amount = null,
        public ?string $transactionId = null,
        public ?string $gatewayStatus = null,
        public array $raw = [],
        public ?string $failureReason = null,
    ) {}

    public function isCompleted(): bool
    {
        return $this->status->isCompleted();
    }
}

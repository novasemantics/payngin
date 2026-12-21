<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Data;

use InvalidArgumentException;
use Novasemantics\Payngin\Money\Money;

final readonly class RefundRequest
{
    private function __construct(
        public Money $amount,
        public ?string $reason = null,
        public ?string $mobile = null,
    ) {
        if (! $amount->isPositive()) {
            throw new InvalidArgumentException('Refund amount must be greater than zero.');
        }
    }

    public static function make(Money $amount): self
    {
        return new self($amount);
    }

    public function reason(string $reason): self
    {
        return new self($this->amount, $reason, $this->mobile);
    }

    public function mobile(string $mobile): self
    {
        return new self($this->amount, $this->reason, $mobile);
    }
}

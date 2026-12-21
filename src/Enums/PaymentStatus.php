<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Enums;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Failed = 'failed';
    case Canceled = 'canceled';
    case Expired = 'expired';
    case Ambiguous = 'ambiguous';
    case PartiallyRefunded = 'partially_refunded';
    case Refunded = 'refunded';

    public function isPaid(): bool
    {
        return $this === self::Paid;
    }

    public function isPending(): bool
    {
        return $this === self::Pending || $this === self::Ambiguous;
    }

    public function isFailure(): bool
    {
        return $this === self::Failed || $this === self::Canceled || $this === self::Expired;
    }

    public function isRefunded(): bool
    {
        return $this === self::PartiallyRefunded || $this === self::Refunded;
    }
}

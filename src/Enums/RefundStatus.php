<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Enums;

enum RefundStatus: string
{
    case Completed = 'completed';
    case Failed = 'failed';

    public function isCompleted(): bool
    {
        return $this === self::Completed;
    }
}

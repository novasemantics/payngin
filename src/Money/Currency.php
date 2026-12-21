<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Money;

enum Currency: string
{
    case NPR = 'NPR';

    public function decimals(): int
    {
        return 2;
    }

    public function symbol(): string
    {
        return $this->value;
    }
}

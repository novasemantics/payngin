<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Money;

enum Currency: string
{
    case NPR = 'NPR';
    case INR = 'INR';
    case USD = 'USD';
    case EUR = 'EUR';
    case GBP = 'GBP';
    case AUD = 'AUD';
    case CAD = 'CAD';
    case SGD = 'SGD';
    case AED = 'AED';
    case JPY = 'JPY';

    public function decimals(): int
    {
        return match ($this) {
            self::JPY => 0,
            default => 2,
        };
    }

    public function symbol(): string
    {
        return match ($this) {
            self::NPR => 'NPR',
            self::INR => '₹',
            self::USD => '$',
            self::EUR => '€',
            self::GBP => '£',
            self::AUD => 'A$',
            self::CAD => 'C$',
            self::SGD => 'S$',
            self::AED => 'AED',
            self::JPY => '¥',
        };
    }
}

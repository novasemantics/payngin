<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Support;

use InvalidArgumentException;
use Novasemantics\Payngin\Money\Currency;
use Novasemantics\Payngin\Money\Money;

final class AmountParser
{
    public static function toMinorUnits(string $value, Currency $currency): int
    {
        $trimmed = trim($value);

        if (preg_match('/^(\d+)(?:\.(\d+))?$/', $trimmed, $matches) !== 1) {
            throw new InvalidArgumentException("Invalid decimal amount [{$value}].");
        }

        $integerPart = $matches[1];
        $fractionPart = $matches[2] ?? '';
        $decimals = $currency->decimals();

        if (strlen($fractionPart) > $decimals) {
            $extra = substr($fractionPart, $decimals);

            if (trim($extra, '0') !== '') {
                throw new InvalidArgumentException("Amount [{$value}] has too many decimal places for currency [{$currency->value}].");
            }

            $fractionPart = substr($fractionPart, 0, $decimals);
        }

        $fractionPart = str_pad($fractionPart, $decimals, '0');

        return ((int) $integerPart) * (10 ** $decimals) + (int) ($fractionPart === '' ? '0' : $fractionPart);
    }

    public static function toMoney(string $value, Currency $currency): Money
    {
        return Money::of(self::toMinorUnits($value, $currency), $currency);
    }
}

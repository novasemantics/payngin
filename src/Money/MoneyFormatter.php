<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Money;

final class MoneyFormatter
{
    public function format(Money $money, ?int $decimals = null, bool $trimTrailingZeros = false): string
    {
        $decimalString = $money->toDecimalString($decimals ?? $money->currency()->decimals(), $trimTrailingZeros);

        if (! str_contains($decimalString, '.')) {
            return $money->currency()->symbol().' '.$this->groupDigits($decimalString);
        }

        [$integerPart, $fractionPart] = explode('.', $decimalString, 2);

        return $money->currency()->symbol().' '.$this->groupDigits($integerPart).'.'.$fractionPart;
    }

    private function groupDigits(string $digits): string
    {
        $grouped = '';
        $length = strlen($digits);

        for ($i = 0; $i < $length; $i++) {
            if ($i > 0 && ($length - $i) % 3 === 0) {
                $grouped .= ',';
            }

            $grouped .= $digits[$i];
        }

        return $grouped;
    }
}

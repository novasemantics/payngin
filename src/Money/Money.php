<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Money;

use InvalidArgumentException;

final readonly class Money
{
    private function __construct(
        private int $minorUnits,
        private Currency $currency,
    ) {
        if ($minorUnits < 0) {
            throw new InvalidArgumentException('Money amount cannot be negative.');
        }
    }

    public static function of(int $minorUnits, Currency $currency): self
    {
        return new self($minorUnits, $currency);
    }

    public static function npr(int $minorUnits): self
    {
        return new self($minorUnits, Currency::NPR);
    }

    public function amount(): int
    {
        return $this->minorUnits;
    }

    public function currency(): Currency
    {
        return $this->currency;
    }

    public function plus(self $other): self
    {
        if (! $this->isSameCurrency($other)) {
            throw new InvalidArgumentException('Money operations require the same currency.');
        }

        return new self($this->minorUnits + $other->minorUnits, $this->currency);
    }

    public function minus(self $other): self
    {
        if (! $this->isSameCurrency($other)) {
            throw new InvalidArgumentException('Money operations require the same currency.');
        }

        if ($other->minorUnits > $this->minorUnits) {
            throw new InvalidArgumentException('Money subtraction would result in a negative amount.');
        }

        return new self($this->minorUnits - $other->minorUnits, $this->currency);
    }

    public function multiply(int $factor): self
    {
        if ($factor < 0) {
            throw new InvalidArgumentException('Money can only be multiplied by a non-negative integer.');
        }

        return new self($this->minorUnits * $factor, $this->currency);
    }

    public function isZero(): bool
    {
        return $this->minorUnits === 0;
    }

    public function isPositive(): bool
    {
        return $this->minorUnits > 0;
    }

    public function equals(self $other): bool
    {
        return $this->isSameCurrency($other) && $this->minorUnits === $other->minorUnits;
    }

    public function isGreaterThan(self $other): bool
    {
        if (! $this->isSameCurrency($other)) {
            throw new InvalidArgumentException('Money operations require the same currency.');
        }

        return $this->minorUnits > $other->minorUnits;
    }

    public function isGreaterThanOrEqualTo(self $other): bool
    {
        if (! $this->isSameCurrency($other)) {
            throw new InvalidArgumentException('Money operations require the same currency.');
        }

        return $this->minorUnits >= $other->minorUnits;
    }

    public function isLessThan(self $other): bool
    {
        if (! $this->isSameCurrency($other)) {
            throw new InvalidArgumentException('Money operations require the same currency.');
        }

        return $this->minorUnits < $other->minorUnits;
    }

    public function isLessThanOrEqualTo(self $other): bool
    {
        if (! $this->isSameCurrency($other)) {
            throw new InvalidArgumentException('Money operations require the same currency.');
        }

        return $this->minorUnits <= $other->minorUnits;
    }

    public function toDecimalString(?int $decimals = null, bool $trimTrailingZeros = false): string
    {
        $currencyDecimals = $this->currency->decimals();
        $targetDecimals = $decimals ?? $currencyDecimals;

        if ($targetDecimals < 0) {
            throw new InvalidArgumentException('Decimal places cannot be negative.');
        }

        if ($targetDecimals === $currencyDecimals) {
            $scaled = $this->minorUnits;
        } elseif ($targetDecimals > $currencyDecimals) {
            $scaled = $this->minorUnits * (10 ** ($targetDecimals - $currencyDecimals));
        } else {
            $divisor = 10 ** ($currencyDecimals - $targetDecimals);

            if ($this->minorUnits % $divisor !== 0) {
                throw new InvalidArgumentException('Money amount cannot be represented exactly with the requested decimal places.');
            }

            $scaled = intdiv($this->minorUnits, $divisor);
        }

        if ($targetDecimals === 0) {
            return (string) $scaled;
        }

        $digits = str_pad((string) $scaled, $targetDecimals + 1, '0', STR_PAD_LEFT);
        $integerPart = substr($digits, 0, $targetDecimals * -1);
        $fractionPart = substr($digits, $targetDecimals * -1);

        if ($trimTrailingZeros) {
            $fractionPart = rtrim($fractionPart, '0');

            if ($fractionPart === '') {
                return $integerPart;
            }
        }

        return $integerPart.'.'.$fractionPart;
    }

    public function format(): string
    {
        return (new MoneyFormatter)->format($this);
    }

    private function isSameCurrency(self $other): bool
    {
        return strcmp($this->currency->value, $other->currency->value) === 0;
    }
}

<?php

declare(strict_types=1);

use Novasemantics\Payngin\Money\Currency;
use Novasemantics\Payngin\Money\Money;
use Novasemantics\Payngin\Money\MoneyFormatter;
use Novasemantics\Payngin\Support\AmountParser;

it('exposes the supported currencies and metadata', function (): void {
    expect(Currency::cases())->toBe([
        Currency::NPR,
        Currency::INR,
        Currency::USD,
        Currency::EUR,
        Currency::GBP,
        Currency::AUD,
        Currency::CAD,
        Currency::SGD,
        Currency::AED,
        Currency::JPY,
    ]);

    foreach (Currency::cases() as $currency) {
        expect($currency->decimals())->toBeIn([0, 2])
            ->and($currency->symbol())->toBeString()->not->toBe('');
    }

    expect(Currency::NPR->value)->toBe('NPR')
        ->and(Currency::NPR->decimals())->toBe(2)
        ->and(Currency::NPR->symbol())->toBe('NPR')
        ->and(Currency::USD->symbol())->toBe('$')
        ->and(Currency::EUR->symbol())->toBe('€')
        ->and(Currency::GBP->symbol())->toBe('£')
        ->and(Currency::INR->symbol())->toBe('₹')
        ->and(Currency::JPY->decimals())->toBe(0);
});

it('creates NPR money from integer minor units', function (): void {
    $money = Money::npr(150050);

    expect($money->amount())->toBe(150050)
        ->and($money->currency())->toBe(Currency::NPR)
        ->and(Money::of(150050, Currency::NPR)->equals($money))->toBeTrue()
        ->and(Money::of(0, Currency::NPR)->isZero())->toBeTrue();
});

it('supports money in all configured currencies', function (Currency $currency, int $minorUnits, string $expectedFormat): void {
    $money = Money::of($minorUnits, $currency);

    expect($money->amount())->toBe($minorUnits)
        ->and($money->currency())->toBe($currency)
        ->and($money->format())->toBe($expectedFormat);
})->with([
    'USD' => [Currency::USD, 150050, '$ 1,500.50'],
    'EUR' => [Currency::EUR, 150000, '€ 1,500.00'],
    'GBP' => [Currency::GBP, 5, '£ 0.05'],
    'INR' => [Currency::INR, 123456, '₹ 1,234.56'],
    'JPY' => [Currency::JPY, 1500, '¥ 1,500'],
]);

it('rejects negative amounts', function (): void {
    Money::npr(-1);
})->throws(InvalidArgumentException::class);

it('performs integer arithmetic and comparisons', function (): void {
    $a = Money::npr(1000);
    $b = Money::npr(250);

    expect($a->plus($b)->amount())->toBe(1250)
        ->and($a->minus($b)->amount())->toBe(750)
        ->and($b->multiply(4)->amount())->toBe(1000)
        ->and($b->multiply(0)->isZero())->toBeTrue()
        ->and($a->isGreaterThan($b))->toBeTrue()
        ->and($a->isGreaterThan(Money::npr(1000)))->toBeFalse()
        ->and($a->isGreaterThanOrEqualTo(Money::npr(1000)))->toBeTrue()
        ->and($b->isLessThan($a))->toBeTrue()
        ->and($b->isLessThan($b))->toBeFalse()
        ->and($b->isLessThanOrEqualTo(Money::npr(250)))->toBeTrue()
        ->and($a->equals(Money::npr(1000)))->toBeTrue()
        ->and($a->equals(Money::npr(999)))->toBeFalse()
        ->and(Money::npr(0)->isZero())->toBeTrue()
        ->and(Money::npr(0)->isPositive())->toBeFalse()
        ->and($a->isPositive())->toBeTrue();
});

it('throws when subtraction would go negative', function (): void {
    Money::npr(100)->minus(Money::npr(101));
})->throws(InvalidArgumentException::class);

it('throws when multiplying by a negative factor', function (): void {
    Money::npr(100)->multiply(-1);
})->throws(InvalidArgumentException::class);

it('formats decimal strings without floats', function (int $minorUnits, ?int $decimals, bool $trim, string $expected): void {
    expect(Money::npr($minorUnits)->toDecimalString($decimals, $trim))->toBe($expected);
})->with([
    'zero' => [0, null, false, '0.00'],
    'five minor units' => [5, null, false, '0.05'],
    'one rupee fifty' => [150, null, false, '1.50'],
    'fifteen rupees' => [1500, null, false, '15.00'],
    '15.50' => [1550, null, false, '15.50'],
    '1500.50' => [150050, null, false, '1500.50'],
    'zero trimmed' => [0, null, true, '0'],
    'whole trimmed' => [100000, null, true, '1000'],
    'fractional trimmed' => [150050, null, true, '1500.5'],
    'zero decimals' => [150000, 0, false, '1500'],
    'one decimal' => [150050, 1, false, '1500.5'],
    'three decimals' => [150050, 3, false, '1500.500'],
    'four decimals' => [5, 4, false, '0.0500'],
    'large amount' => [9223372036854775807, null, false, '92233720368547758.07'],
]);

it('throws when a decimal representation cannot be exact', function (int $decimals): void {
    Money::npr(150050)->toDecimalString($decimals);
})->with([
    'zero decimals' => [0],
    'negative decimals' => [-1],
])->throws(InvalidArgumentException::class);

it('formats display strings with grouping', function (): void {
    expect(Money::npr(150050)->format())->toBe('NPR 1,500.50')
        ->and(Money::npr(0)->format())->toBe('NPR 0.00')
        ->and(Money::npr(5)->format())->toBe('NPR 0.05')
        ->and(Money::npr(100000)->format())->toBe('NPR 1,000.00')
        ->and(Money::npr(1234567890)->format())->toBe('NPR 12,345,678.90');
});

it('supports custom formatting through the formatter', function (): void {
    $formatter = new MoneyFormatter;

    expect($formatter->format(Money::npr(150000), 0, false))->toBe('NPR 1,500')
        ->and($formatter->format(Money::npr(100000), null, true))->toBe('NPR 1,000')
        ->and($formatter->format(Money::npr(150050), null, true))->toBe('NPR 1,500.5')
        ->and($formatter->format(Money::npr(150050), 3))->toBe('NPR 1,500.500')
        ->and($formatter->format(Money::npr(1234567890)))->toBe('NPR 12,345,678.90');
});

it('parses decimal strings into minor units', function (string $value, int $expected): void {
    expect(AmountParser::toMinorUnits($value, Currency::NPR))->toBe($expected);
})->with([
    'zero' => ['0', 0],
    'whole rupees' => ['1500', 150000],
    'fractional' => ['1500.50', 150050],
    'single decimal' => ['0.5', 50],
    'two decimals' => ['0.05', 5],
    'whitespace trimmed' => [' 12.34 ', 1234],
    'trailing zeros' => ['12.340', 1234],
    'many trailing zeros' => ['12.34000', 1234],
    'leading zeros' => ['0001.50', 150],
]);

it('rejects malformed decimal amounts', function (string $value): void {
    AmountParser::toMinorUnits($value, Currency::NPR);
})->with([
    'empty' => [''],
    'non numeric' => ['abc'],
    'negative' => ['-1'],
    'too many decimal places' => ['12.345'],
    'multiple dots' => ['1.2.3'],
    'leading dot' => ['.50'],
    'trailing dot' => ['12.'],
    'thousands separator' => ['1,000'],
])->throws(InvalidArgumentException::class);

it('parses decimal strings into Money', function (): void {
    $money = AmountParser::toMoney('1500.50', Currency::NPR);

    expect($money)->toBeInstanceOf(Money::class)
        ->and($money->amount())->toBe(150050)
        ->and($money->currency())->toBe(Currency::NPR)
        ->and($money->equals(Money::npr(150050)))->toBeTrue();
});

it('handles zero-decimal currencies in parsing and formatting', function (): void {
    $yen = AmountParser::toMoney('1500', Currency::JPY);

    expect($yen->amount())->toBe(1500)
        ->and($yen->toDecimalString())->toBe('1500')
        ->and($yen->format())->toBe('¥ 1,500');

    expect(fn () => AmountParser::toMinorUnits('10.5', Currency::JPY))
        ->toThrow(InvalidArgumentException::class);
});

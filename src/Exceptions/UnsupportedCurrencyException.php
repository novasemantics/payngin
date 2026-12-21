<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Exceptions;

use Novasemantics\Payngin\Money\Currency;

final class UnsupportedCurrencyException extends PaynginException
{
    public function __construct(
        public readonly string $gateway,
        public readonly Currency $currency,
    ) {
        parent::__construct("Gateway [{$gateway}] does not support currency [{$currency->value}].");
    }
}

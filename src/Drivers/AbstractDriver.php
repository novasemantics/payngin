<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Drivers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Novasemantics\Payngin\Contracts\Driver as DriverContract;
use Novasemantics\Payngin\Contracts\SupportsRefunds;
use Novasemantics\Payngin\Data\Capabilities;
use Novasemantics\Payngin\Data\Initiation;
use Novasemantics\Payngin\Data\PaymentRequest;
use Novasemantics\Payngin\Data\PaymentResult;
use Novasemantics\Payngin\Exceptions\InvalidPaymentRequestException;
use Novasemantics\Payngin\Exceptions\UnsupportedCurrencyException;
use Novasemantics\Payngin\Money\Currency;
use Novasemantics\Payngin\Money\Money;
use Novasemantics\Payngin\Support\DriverConfig;
use Novasemantics\Payngin\Support\NepalTime;

abstract class AbstractDriver implements DriverContract
{
    public function __construct(
        protected readonly DriverConfig $config,
    ) {}

    public function config(): DriverConfig
    {
        return $this->config;
    }

    public function name(): string
    {
        return $this->config->driver;
    }

    public function capabilities(): Capabilities
    {
        $refunds = $this instanceof SupportsRefunds;

        return new Capabilities(
            refunds: $refunds,
            partialRefunds: $refunds && $this->supportsPartialRefunds(),
            statusLookup: $this->statusLookup(),
        );
    }

    public function supports(string $capability): bool
    {
        return $this->capabilities()->supports($capability);
    }

    abstract public function createPayment(PaymentRequest $request): Initiation;

    abstract public function verify(Request $request, ?Money $amount = null): PaymentResult;

    abstract public function lookup(string $referenceId, Money $amount): PaymentResult;

    protected function supportsPartialRefunds(): bool
    {
        return true;
    }

    protected function statusLookup(): bool
    {
        return true;
    }

    /**
     * @return list<Currency>
     */
    protected function supportedCurrencies(): array
    {
        return [Currency::NPR];
    }

    protected function assertCurrency(Money $money): Money
    {
        if (! in_array($money->currency(), $this->supportedCurrencies(), true)) {
            throw new UnsupportedCurrencyException($this->name(), $money->currency());
        }

        return $money;
    }

    protected function minAmount(): ?Money
    {
        return null;
    }

    protected function maxAmount(): ?Money
    {
        return null;
    }

    protected function assertAmountWithinBounds(Money $amount): Money
    {
        $min = $this->minAmount();

        if ($min !== null && $amount->isLessThan($min)) {
            throw InvalidPaymentRequestException::forField(
                'amount',
                "Amount must be at least {$min->format()} for gateway [{$this->name()}]."
            );
        }

        $max = $this->maxAmount();

        if ($max !== null && $amount->isGreaterThan($max)) {
            throw InvalidPaymentRequestException::forField(
                'amount',
                "Amount must not exceed {$max->format()} for gateway [{$this->name()}]."
            );
        }

        return $amount;
    }

    protected function http(): PendingRequest
    {
        $timeout = config('payngin.http.timeout', 15);
        $connectTimeout = config('payngin.http.connect_timeout', 5);

        return app(HttpFactory::class)
            ->timeout(is_int($timeout) ? $timeout : (int) $timeout)
            ->connectTimeout(is_int($connectTimeout) ? $connectTimeout : (int) $connectTimeout)
            ->acceptJson();
    }

    protected function nowInNepal(): CarbonImmutable
    {
        return NepalTime::now();
    }

    protected function generateReferenceId(): string
    {
        return Str::upper(Str::random(16));
    }

    protected function ensureMaxLength(string $value, int $maxLength, string $field): string
    {
        if (mb_strlen($value) > $maxLength) {
            throw InvalidPaymentRequestException::forField($field, "Must not exceed {$maxLength} characters.");
        }

        return $value;
    }
}

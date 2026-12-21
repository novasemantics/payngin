<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Data;

use Novasemantics\Payngin\Exceptions\InvalidPaymentRequestException;
use Novasemantics\Payngin\Money\Money;

final readonly class PaymentRequest
{
    /**
     * @param  array<string, mixed>  $options
     */
    private function __construct(
        public Money $amount,
        public string $reference,
        public ?string $description = null,
        public ?Customer $customer = null,
        public ?string $successUrl = null,
        public ?string $failureUrl = null,
        public array $options = [],
    ) {
        if (! $amount->isPositive()) {
            throw InvalidPaymentRequestException::forField('amount', 'Amount must be greater than zero.');
        }

        if (trim($reference) === '') {
            throw InvalidPaymentRequestException::forField('reference', 'Reference must not be empty.');
        }

        $this->assertValidUrl('successUrl', $successUrl);
        $this->assertValidUrl('failureUrl', $failureUrl);
    }

    public static function make(Money $amount, string $reference): self
    {
        return new self($amount, $reference);
    }

    public function description(string $description): self
    {
        return $this->copy(description: $description);
    }

    public function customer(?string $name = null, ?string $email = null, ?string $phone = null): self
    {
        return $this->copy(customer: Customer::make($name, $email, $phone));
    }

    public function withCustomer(Customer $customer): self
    {
        return $this->copy(customer: $customer);
    }

    public function returnUrl(string $url): self
    {
        $this->assertValidUrl('successUrl', $url);
        $this->assertValidUrl('failureUrl', $url);

        return $this->copy(successUrl: $url, failureUrl: $url);
    }

    public function successUrl(string $url): self
    {
        return $this->copy(successUrl: $url);
    }

    public function failureUrl(string $url): self
    {
        return $this->copy(failureUrl: $url);
    }

    public function option(string $key, mixed $value): self
    {
        return $this->copy(options: [...$this->options, $key => $value]);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function options(array $options): self
    {
        return $this->copy(options: $options);
    }

    private function assertValidUrl(string $field, ?string $url): void
    {
        if ($url === null) {
            return;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);

        if (filter_var($url, FILTER_VALIDATE_URL) === false || ! in_array($scheme, ['http', 'https'], true)) {
            throw InvalidPaymentRequestException::forField($field, 'Must be a valid http(s) URL.');
        }
    }

    /**
     * @param  array<string, mixed>|null  $options
     */
    private function copy(
        ?string $description = null,
        ?Customer $customer = null,
        ?string $successUrl = null,
        ?string $failureUrl = null,
        ?array $options = null,
    ): self {
        return new self(
            amount: $this->amount,
            reference: $this->reference,
            description: $description ?? $this->description,
            customer: $customer ?? $this->customer,
            successUrl: $successUrl ?? $this->successUrl,
            failureUrl: $failureUrl ?? $this->failureUrl,
            options: $options ?? $this->options,
        );
    }
}

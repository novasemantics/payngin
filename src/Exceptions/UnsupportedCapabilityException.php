<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Exceptions;

final class UnsupportedCapabilityException extends PaynginException
{
    public function __construct(
        public readonly string $gateway,
        public readonly string $capability,
        ?string $message = null,
    ) {
        parent::__construct($message ?? "Gateway [{$gateway}] does not support the [{$capability}] capability.");
    }

    public static function forGateway(string $gateway, string $capability): self
    {
        return new self($gateway, $capability);
    }
}

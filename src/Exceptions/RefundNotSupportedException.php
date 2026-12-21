<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Exceptions;

final class RefundNotSupportedException extends PaynginException
{
    public function __construct(public readonly string $gateway)
    {
        parent::__construct("Gateway [{$gateway}] does not support refunds.");
    }

    public static function forGateway(string $gateway): self
    {
        return new self($gateway);
    }
}

<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Exceptions;

final class InvalidSignatureException extends InvalidCallbackException
{
    public static function forGateway(string $gateway): self
    {
        return new self("Invalid payment callback signature for gateway [{$gateway}].");
    }
}

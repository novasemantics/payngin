<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Exceptions;

class InvalidCallbackException extends PaynginException
{
    public static function because(string $reason): self
    {
        return new self("Invalid payment callback: {$reason}");
    }
}

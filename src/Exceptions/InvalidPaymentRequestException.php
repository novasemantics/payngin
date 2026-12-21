<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Exceptions;

final class InvalidPaymentRequestException extends PaynginException
{
    public static function because(string $reason): self
    {
        return new self($reason);
    }

    public static function forField(string $field, string $reason): self
    {
        return new self("Invalid payment request field [{$field}]: {$reason}");
    }
}

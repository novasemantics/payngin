<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Exceptions;

use Throwable;

final class RefundFailedException extends RefundException
{
    public function __construct(
        public readonly string $gateway,
        string $reason,
        ?Throwable $previous = null,
    ) {
        parent::__construct("Refund failed for gateway [{$gateway}]: {$reason}", 0, $previous);
    }

    public static function dueTo(string $gateway, string $reason, ?Throwable $previous = null): self
    {
        return new self($gateway, $reason, $previous);
    }
}

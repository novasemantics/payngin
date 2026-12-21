<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Exceptions;

final class DriverNotFoundException extends PaynginException
{
    public function __construct(public readonly string $driver)
    {
        parent::__construct("Payngin driver [{$driver}] is not defined.");
    }

    public static function forDriver(string $driver): self
    {
        return new self($driver);
    }
}

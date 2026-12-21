<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Exceptions;

use Throwable;

final class DriverNotConfiguredException extends PaynginException
{
    /**
     * @param  list<string>  $missingKeys
     */
    public function __construct(
        public readonly string $driver,
        public readonly array $missingKeys = [],
        ?Throwable $previous = null,
    ) {
        $message = "Payngin driver [{$driver}] is not configured.";

        if ($missingKeys !== []) {
            $message .= ' Missing config keys: '.implode(', ', $missingKeys).'.';
        }

        parent::__construct($message, 0, $previous);
    }
}

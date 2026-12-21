<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Support;

use Carbon\CarbonImmutable;

final class NepalTime
{
    public const TIMEZONE = 'Asia/Kathmandu';

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE);
    }
}

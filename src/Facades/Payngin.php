<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Facades;

use Illuminate\Support\Facades\Facade;
use Novasemantics\Payngin\Contracts\Gateway;
use Novasemantics\Payngin\Data\Capabilities;

/**
 * @method static Gateway driver(string $driver)
 * @method static Gateway esewa()
 * @method static Gateway khalti()
 * @method static Gateway fonepay()
 * @method static Gateway connectips()
 * @method static Gateway stripe()
 * @method static array<string, Capabilities> available()
 * @method static Capabilities capabilities(string $name)
 * @method static \Novasemantics\Payngin\Payngin extend(string $name, callable $creator)
 * @method static void forgetDrivers()
 *
 * @see \Novasemantics\Payngin\Payngin
 */
class Payngin extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'payngin';
    }
}

<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Contracts;

use Novasemantics\Payngin\Support\DriverConfig;

interface Driver extends Gateway
{
    public function __construct(DriverConfig $config);
}

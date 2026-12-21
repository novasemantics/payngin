<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Tests;

use Novasemantics\Payngin\PaynginServiceProvider;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            PaynginServiceProvider::class,
        ];
    }
}

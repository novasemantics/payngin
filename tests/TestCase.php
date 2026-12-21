<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Tests;

use Illuminate\Support\Str;
use Novasemantics\Payngin\PaynginServiceProvider;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Str::createRandomStringsUsing(static fn (int $length): string => str_repeat('X', $length));
    }

    protected function tearDown(): void
    {
        Str::createRandomStringsNormally();

        parent::tearDown();
    }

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

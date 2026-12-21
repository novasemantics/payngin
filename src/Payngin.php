<?php

declare(strict_types=1);

namespace Novasemantics\Payngin;

use BadMethodCallException;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Novasemantics\Payngin\Contracts\Driver as DriverContract;
use Novasemantics\Payngin\Contracts\Gateway;
use Novasemantics\Payngin\Data\Capabilities;
use Novasemantics\Payngin\Exceptions\DriverNotConfiguredException;
use Novasemantics\Payngin\Exceptions\DriverNotFoundException;
use Novasemantics\Payngin\Support\DriverConfig;

final class Payngin
{
    /**
     * Built-in drivers: [driver name => [sub-namespace, class name]].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const BUILT_IN_DRIVERS = [
        'esewa' => ['Esewa', 'EsewaDriver'],
        'khalti' => ['Khalti', 'KhaltiDriver'],
        'fonepay' => ['Fonepay', 'FonepayDriver'],
        'connectips' => ['Connectips', 'ConnectipsDriver'],
        'stripe' => ['Stripe', 'StripeDriver'],
    ];

    /**
     * @var array<string, Gateway>
     */
    private array $drivers = [];

    /**
     * @var array<string, callable(Container, array<string, mixed>): mixed>
     */
    private array $customCreators = [];

    public function __construct(
        private readonly Container $app,
    ) {}

    public function driver(string $name): Gateway
    {
        if (isset($this->drivers[$name])) {
            return $this->drivers[$name];
        }

        return $this->drivers[$name] = $this->createDriver($name);
    }

    /**
     * @return array<string, Capabilities>
     */
    public function available(): array
    {
        $configuredDrivers = config('payngin.drivers', []);
        $configuredDriverNames = is_array($configuredDrivers) ? array_keys($configuredDrivers) : [];

        $names = array_values(array_unique(array_filter([
            ...array_keys(self::BUILT_IN_DRIVERS),
            ...$configuredDriverNames,
            ...array_keys($this->customCreators),
        ], static fn (mixed $name): bool => is_string($name) && $name !== '')));

        $available = [];

        foreach ($names as $name) {
            try {
                $available[$name] = $this->driver($name)->capabilities();
            } catch (DriverNotConfiguredException|DriverNotFoundException) {
                continue;
            }
        }

        return $available;
    }

    public function capabilities(string $name): Capabilities
    {
        return $this->driver($name)->capabilities();
    }

    public function extend(string $name, callable $creator): self
    {
        $this->customCreators[$name] = $creator;
        unset($this->drivers[$name]);

        return $this;
    }

    public function forgetDrivers(): void
    {
        $this->drivers = [];
    }

    /**
     * Fluent driver accessors: Payngin::esewa(), Payngin::khalti(), etc.
     *
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        if ($this->isDriverName($name)) {
            return $this->driver($name);
        }

        throw new BadMethodCallException(sprintf('Call to undefined method %s::%s().', self::class, $name));
    }

    private function createDriver(string $name): Gateway
    {
        $rawConfig = config("payngin.drivers.{$name}", []);
        $config = is_array($rawConfig) ? $rawConfig : [];

        if (isset($this->customCreators[$name])) {
            $driver = ($this->customCreators[$name])($this->app, $config);

            if (! $driver instanceof Gateway) {
                throw new InvalidArgumentException("Custom Payngin driver [{$name}] must implement ".Gateway::class.'.');
            }

            return $driver;
        }

        $class = $this->builtInDriverClass($name);

        if ($class === null || ! class_exists($class)) {
            throw DriverNotFoundException::forDriver($name);
        }

        $driver = $this->app->make($class, ['config' => new DriverConfig($name, $config)]);

        if (! $driver instanceof DriverContract) {
            throw new InvalidArgumentException("Payngin driver [{$name}] must implement ".DriverContract::class.'.');
        }

        return $driver;
    }

    private function builtInDriverClass(string $name): ?string
    {
        if (! isset(self::BUILT_IN_DRIVERS[$name])) {
            return null;
        }

        [$namespace, $class] = self::BUILT_IN_DRIVERS[$name];

        return __NAMESPACE__.'\\Drivers\\'.$namespace.'\\'.$class;
    }

    private function isDriverName(string $name): bool
    {
        if (array_key_exists($name, self::BUILT_IN_DRIVERS) || array_key_exists($name, $this->customCreators)) {
            return true;
        }

        return config("payngin.drivers.{$name}") !== null;
    }
}

<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Support;

use Illuminate\Support\Arr;
use Novasemantics\Payngin\Exceptions\DriverNotConfiguredException;

final readonly class DriverConfig
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        public string $driver,
        public array $config = [],
    ) {}

    public function has(string $key): bool
    {
        $value = Arr::get($this->config, $key);

        if ($value === null) {
            return false;
        }

        if (is_string($value)) {
            return trim($value) !== '';
        }

        if (is_array($value)) {
            return $value !== [];
        }

        return true;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->config, $key, $default);
    }

    public function requireString(string $key): string
    {
        if (! $this->has($key)) {
            throw new DriverNotConfiguredException($this->driver, ["payngin.drivers.{$this->driver}.{$key}"]);
        }

        $value = $this->get($key);

        if (! is_string($value) || trim($value) === '') {
            throw new DriverNotConfiguredException($this->driver, ["payngin.drivers.{$this->driver}.{$key}"]);
        }

        return $value;
    }

    public function requireInt(string $key): int
    {
        if (! $this->has($key)) {
            throw new DriverNotConfiguredException($this->driver, ["payngin.drivers.{$this->driver}.{$key}"]);
        }

        $value = $this->get($key);

        if (! is_int($value) && ! (is_string($value) && is_numeric($value))) {
            throw new DriverNotConfiguredException($this->driver, ["payngin.drivers.{$this->driver}.{$key}"]);
        }

        return (int) $value;
    }

    public function string(string $key, ?string $default = null): ?string
    {
        $value = $this->get($key, $default);

        return is_string($value) && trim($value) !== '' ? $value : $default;
    }

    public function int(string $key, int $default): int
    {
        $value = $this->get($key, $default);

        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && is_numeric($value) ? (int) $value : $default;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->get($key, $default);

        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function array(string $key): array
    {
        $value = $this->get($key, []);

        return is_array($value) ? $value : [];
    }
}

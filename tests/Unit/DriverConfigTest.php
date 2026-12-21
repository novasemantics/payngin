<?php

declare(strict_types=1);

use Novasemantics\Payngin\Exceptions\DriverNotConfiguredException;
use Novasemantics\Payngin\Support\DriverConfig;

it('reads values with dot notation and defaults', function (): void {
    $config = new DriverConfig('demo', [
        'merchant_id' => '123',
        'nested' => ['key' => 'value'],
        'timeout' => '30',
        'flag' => 'true',
        'empty_string' => '   ',
        'empty_array' => [],
        'nullable' => null,
    ]);

    expect($config->get('merchant_id'))->toBe('123')
        ->and($config->get('nested.key'))->toBe('value')
        ->and($config->get('missing', 'fallback'))->toBe('fallback')
        ->and($config->has('merchant_id'))->toBeTrue()
        ->and($config->has('nested.key'))->toBeTrue()
        ->and($config->has('empty_string'))->toBeFalse()
        ->and($config->has('empty_array'))->toBeFalse()
        ->and($config->has('nullable'))->toBeFalse()
        ->and($config->has('missing'))->toBeFalse();
});

it('returns typed optional values', function (): void {
    $config = new DriverConfig('demo', [
        'string' => 'hello',
        'blank' => '  ',
        'int' => 42,
        'numeric' => '7',
        'bool_true' => 'true',
        'bool_false' => false,
        'array' => ['a' => 1],
        'not_array' => 'nope',
    ]);

    expect($config->string('string'))->toBe('hello')
        ->and($config->string('blank', 'fallback'))->toBe('fallback')
        ->and($config->string('missing'))->toBeNull()
        ->and($config->int('int', 1))->toBe(42)
        ->and($config->int('numeric', 1))->toBe(7)
        ->and($config->int('missing', 1))->toBe(1)
        ->and($config->int('string', 9))->toBe(9)
        ->and($config->bool('bool_true'))->toBeTrue()
        ->and($config->bool('bool_false', true))->toBeFalse()
        ->and($config->bool('missing', true))->toBeTrue()
        ->and($config->array('array'))->toBe(['a' => 1])
        ->and($config->array('not_array'))->toBe([]);
});

it('requires strings with descriptive missing-key errors', function (): void {
    $config = new DriverConfig('khalti', ['secret_key' => '']);

    try {
        $config->requireString('secret_key');
        $this->fail('Expected DriverNotConfiguredException was not thrown.');
    } catch (DriverNotConfiguredException $exception) {
        expect($exception->driver)->toBe('khalti')
            ->and($exception->missingKeys)->toBe(['payngin.drivers.khalti.secret_key'])
            ->and($exception->getMessage())->toContain('payngin.drivers.khalti.secret_key');
    }

    expect((new DriverConfig('khalti', ['secret_key' => 'abc']))->requireString('secret_key'))->toBe('abc')
        ->and(fn () => (new DriverConfig('khalti', ['secret_key' => '  ']))->requireString('secret_key'))
        ->toThrow(DriverNotConfiguredException::class);
});

it('requires integers', function (): void {
    $config = new DriverConfig('demo', ['count' => '5']);

    expect($config->requireInt('count'))->toBe(5)
        ->and(fn () => $config->requireInt('missing'))->toThrow(DriverNotConfiguredException::class);

    expect(fn () => (new DriverConfig('demo', ['count' => 'abc']))->requireInt('count'))
        ->toThrow(DriverNotConfiguredException::class);
});

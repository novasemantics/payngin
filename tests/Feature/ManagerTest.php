<?php

declare(strict_types=1);

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use Novasemantics\Payngin\Data\Capabilities;
use Novasemantics\Payngin\Drivers\Connectips\ConnectipsDriver;
use Novasemantics\Payngin\Drivers\Esewa\EsewaDriver;
use Novasemantics\Payngin\Drivers\Fonepay\FonepayDriver;
use Novasemantics\Payngin\Drivers\Khalti\KhaltiDriver;
use Novasemantics\Payngin\Drivers\Stripe\StripeDriver;
use Novasemantics\Payngin\Exceptions\DriverNotConfiguredException;
use Novasemantics\Payngin\Exceptions\DriverNotFoundException;
use Novasemantics\Payngin\Facades\Payngin as PaynginFacade;
use Novasemantics\Payngin\Payngin;
use Novasemantics\Payngin\PaynginServiceProvider;
use Novasemantics\Payngin\Support\Capability;
use Novasemantics\Payngin\Tests\Fakes\FakeGateway;

function configureAllPaynginDrivers(): void
{
    config()->set('payngin.drivers.esewa.product_code', 'EPAYTEST');
    config()->set('payngin.drivers.esewa.secret_key', 'esewa-test-secret');

    config()->set('payngin.drivers.khalti.secret_key', 'khalti-test-secret');
    config()->set('payngin.drivers.khalti.website_url', 'https://shop.test');

    config()->set('payngin.drivers.fonepay.merchant_code', 'MERCHANT1');
    config()->set('payngin.drivers.fonepay.secret_key', 'fonepay-test-secret');

    config()->set('payngin.drivers.connectips.merchant_id', '550');
    config()->set('payngin.drivers.connectips.app_id', 'MER-550-APP-1');
    config()->set('payngin.drivers.connectips.app_name', 'Manager Test');
    config()->set('payngin.drivers.connectips.password', 'api-password');
    config()->set('payngin.drivers.connectips.certificate_path', dirname(__DIR__).'/Fixtures/connectips/test-creditor.pfx');
    config()->set('payngin.drivers.connectips.certificate_password', 'test-password');

    config()->set('payngin.drivers.stripe.secret_key', 'stripe-test-secret');
}

function paynginManager(): Payngin
{
    return app(Payngin::class);
}

it('merges the simplified package configuration', function (): void {
    expect(array_keys(config('payngin')))->toEqualCanonicalizing(['http', 'drivers'])
        ->and(config('payngin.default'))->toBeNull()
        ->and(config('payngin.http.timeout'))->toBeInt()
        ->and(config('payngin.http.connect_timeout'))->toBeInt()
        ->and(array_keys(config('payngin.drivers')))->toBe(['esewa', 'khalti', 'fonepay', 'connectips', 'stripe']);

    foreach (['default', 'currency', 'routes', 'database', 'reconcile', 'log', 'redirects', 'qr'] as $key) {
        expect(config("payngin.{$key}"))->toBeNull();
    }

    foreach (array_keys(config('payngin.drivers')) as $driver) {
        expect(config("payngin.drivers.{$driver}.currency"))->toBeNull()
            ->and(config("payngin.drivers.{$driver}.qr"))->toBeNull()
            ->and(config("payngin.drivers.{$driver}.webhook"))->toBeNull()
            ->and(config("payngin.drivers.{$driver}.webhooks"))->toBeNull();
    }
});

it('publishes the config file under the payngin-config tag', function (): void {
    $paths = ServiceProvider::pathsToPublish(PaynginServiceProvider::class, 'payngin-config');
    $normalizedSources = array_map(
        static fn (string $path): string => realpath($path) ?: $path,
        array_keys($paths),
    );

    expect($normalizedSources)->toContain(realpath(__DIR__.'/../../config/payngin.php'));
});

it('registers no package routes', function (): void {
    $routes = app('router')->getRoutes()->getRoutes();
    $names = array_values(array_filter(array_map(
        static fn ($route): ?string => $route->getName(),
        $routes,
    )));

    $paynginRoutes = array_values(array_filter(
        $names,
        static fn (string $name): bool => str_starts_with($name, 'payngin.'),
    ));

    expect($paynginRoutes)->toBe([]);
});

it('binds the manager as a singleton and facade alias', function (): void {
    $manager = paynginManager();

    expect($manager)->toBeInstanceOf(Payngin::class)
        ->and(app('payngin'))->toBe($manager)
        ->and(app(Payngin::class))->toBe($manager);
});

it('requires an explicit driver name and has no default driver', function (): void {
    configureAllPaynginDrivers();
    $manager = paynginManager();

    expect(array_key_exists('default', config('payngin')))->toBeFalse()
        ->and(fn () => $manager->driver())->toThrow(ArgumentCountError::class)
        ->and(fn () => $manager->capabilities())->toThrow(ArgumentCountError::class)
        ->and(fn () => PaynginFacade::driver())->toThrow(ArgumentCountError::class);
});

it('resolves built-in drivers through explicit and fluent accessors to the same cached instance', function (): void {
    configureAllPaynginDrivers();
    $manager = paynginManager();

    $drivers = [
        'esewa' => EsewaDriver::class,
        'khalti' => KhaltiDriver::class,
        'fonepay' => FonepayDriver::class,
        'connectips' => ConnectipsDriver::class,
        'stripe' => StripeDriver::class,
    ];

    foreach ($drivers as $name => $class) {
        $explicit = $manager->driver($name);

        expect($explicit)->toBeInstanceOf($class)
            ->and($explicit->name())->toBe($name)
            ->and($manager->driver($name))->toBe($explicit)
            ->and($manager->{$name}())->toBe($explicit)
            ->and(PaynginFacade::{$name}())->toBe($explicit)
            ->and(PaynginFacade::driver($name))->toBe($explicit);
    }
});

it('passes config to custom driver creators and caches the gateway', function (): void {
    $manager = paynginManager();
    config()->set('payngin.drivers.custom', ['merchant' => 'abc']);

    $capturedApp = null;
    $capturedConfig = null;

    $result = $manager->extend('custom', function (Container $app, array $config) use (&$capturedApp, &$capturedConfig): FakeGateway {
        $capturedApp = $app;
        $capturedConfig = $config;

        return new FakeGateway('custom', config: $config);
    });

    expect($result)->toBe($manager);

    $gateway = $manager->driver('custom');

    expect($gateway)->toBeInstanceOf(FakeGateway::class)
        ->and($capturedApp)->toBe(app())
        ->and($capturedConfig)->toBe(['merchant' => 'abc'])
        ->and($gateway->config)->toBe(['merchant' => 'abc'])
        ->and($manager->custom())->toBe($gateway)
        ->and($manager->driver('custom'))->toBe($gateway);
});

it('rejects custom driver creators that do not return a gateway', function (): void {
    $manager = paynginManager();
    $manager->extend('broken', fn (): stdClass => new stdClass);

    expect(fn () => $manager->driver('broken'))->toThrow(InvalidArgumentException::class);
});

it('rejects unknown drivers and fluent accessors', function (): void {
    $manager = paynginManager();

    try {
        $manager->driver('ghost');
        $this->fail('Expected DriverNotFoundException was not thrown.');
    } catch (DriverNotFoundException $exception) {
        expect($exception->driver)->toBe('ghost')
            ->and($exception->getMessage())->toContain('ghost');
    }

    expect(fn () => $manager->driver('missing'))->toThrow(DriverNotFoundException::class)
        ->and(fn () => $manager->missing())->toThrow(BadMethodCallException::class)
        ->and(fn () => PaynginFacade::missing())->toThrow(BadMethodCallException::class);
});

it('throws when a built-in driver is missing required config', function (): void {
    config()->set('payngin.drivers.esewa', []);
    $manager = paynginManager();

    expect(fn () => $manager->driver('esewa'))->toThrow(DriverNotConfiguredException::class);
});

it('lists only configured drivers with their capabilities', function (): void {
    $manager = paynginManager();

    expect($manager->available())->toBe([]);

    configureAllPaynginDrivers();
    config()->set('payngin.drivers.fonepay', ['merchant_code' => 'MERCHANT1']);
    config()->set('payngin.drivers.connectips', []);
    config()->set('payngin.drivers.custom', ['merchant' => 'abc']);
    $manager->extend('custom', fn (Container $app, array $config): FakeGateway => new FakeGateway('custom', config: $config));
    $manager->forgetDrivers();

    $available = $manager->available();

    expect(array_keys($available))->toEqualCanonicalizing(['esewa', 'khalti', 'stripe', 'custom'])
        ->and($available['esewa'])->toBeInstanceOf(Capabilities::class)
        ->and($available['esewa']->toArray())->toBe([
            'refunds' => false,
            'partial_refunds' => false,
            'status_lookup' => true,
        ])
        ->and($available['khalti']->toArray())->toBe([
            'refunds' => true,
            'partial_refunds' => true,
            'status_lookup' => true,
        ])
        ->and($available['stripe']->toArray())->toBe([
            'refunds' => true,
            'partial_refunds' => true,
            'status_lookup' => true,
        ]);
});

it('reports capabilities for named drivers', function (): void {
    configureAllPaynginDrivers();
    $manager = paynginManager();

    expect($manager->capabilities('esewa')->toArray())->toBe([
        'refunds' => false,
        'partial_refunds' => false,
        'status_lookup' => true,
    ])
        ->and($manager->capabilities('esewa')->toArray())->toBe($manager->driver('esewa')->capabilities()->toArray())
        ->and($manager->capabilities('khalti')->toArray())->toBe([
            'refunds' => true,
            'partial_refunds' => true,
            'status_lookup' => true,
        ])
        ->and($manager->capabilities('khalti')->toArray())->toBe($manager->driver('khalti')->capabilities()->toArray())
        ->and($manager->capabilities('connectips')->supports(Capability::REFUNDS))->toBeFalse()
        ->and($manager->capabilities('khalti')->supports(Capability::REFUNDS))->toBeTrue();
});

it('forgets cached drivers on request', function (): void {
    configureAllPaynginDrivers();
    $manager = paynginManager();

    $calls = 0;
    $manager->extend('fake', function () use (&$calls): FakeGateway {
        $calls++;

        return new FakeGateway('fake');
    });

    $first = $manager->driver('fake');
    $manager->forgetDrivers();
    $second = $manager->driver('fake');

    expect($first)->not->toBe($second)
        ->and($calls)->toBe(2);

    $esewa = $manager->driver('esewa');
    $manager->forgetDrivers();

    expect($manager->driver('esewa'))->not->toBe($esewa);
});

it('proxies driver calls through the facade', function (): void {
    configureAllPaynginDrivers();
    config()->set('payngin.drivers.custom', ['merchant' => 'abc']);
    $manager = paynginManager();
    $manager->extend('custom', fn (Container $app, array $config): FakeGateway => new FakeGateway('custom', config: $config));

    $gateway = $manager->driver('custom');

    expect(PaynginFacade::getFacadeRoot())->toBe($manager)
        ->and(PaynginFacade::driver('custom'))->toBe($gateway)
        ->and(PaynginFacade::custom())->toBe($gateway)
        ->and(PaynginFacade::driver('esewa'))->toBe($manager->driver('esewa'))
        ->and(PaynginFacade::capabilities('esewa')->toArray())->toBe([
            'refunds' => false,
            'partial_refunds' => false,
            'status_lookup' => true,
        ])
        ->and(PaynginFacade::available())->toHaveKey('esewa');

    PaynginFacade::forgetDrivers();

    expect($manager->driver('custom'))->not->toBe($gateway);
});

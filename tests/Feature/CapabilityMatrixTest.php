<?php

declare(strict_types=1);

use Novasemantics\Payngin\Contracts\SupportsRefunds;
use Novasemantics\Payngin\Data\Capabilities;
use Novasemantics\Payngin\Drivers\AbstractDriver;
use Novasemantics\Payngin\Drivers\Connectips\ConnectipsDriver;
use Novasemantics\Payngin\Drivers\Esewa\EsewaDriver;
use Novasemantics\Payngin\Drivers\Fonepay\FonepayDriver;
use Novasemantics\Payngin\Drivers\Khalti\KhaltiDriver;
use Novasemantics\Payngin\Drivers\Stripe\StripeDriver;
use Novasemantics\Payngin\Support\Capability;
use Novasemantics\Payngin\Support\DriverConfig;

function capabilityMatrixDriver(string $gateway): AbstractDriver
{
    $connectipsFixture = dirname(__DIR__).'/Fixtures/connectips/test-creditor.pfx';

    return match ($gateway) {
        'esewa' => new EsewaDriver(new DriverConfig('esewa', [
            'environment' => 'sandbox',
            'product_code' => 'EPAYTEST',
            'secret_key' => 'esewa-test-secret',
        ])),
        'khalti' => new KhaltiDriver(new DriverConfig('khalti', [
            'environment' => 'sandbox',
            'secret_key' => 'khalti-test-secret',
            'website_url' => 'https://shop.test',
        ])),
        'fonepay' => new FonepayDriver(new DriverConfig('fonepay', [
            'environment' => 'sandbox',
            'merchant_code' => 'MERCHANT1',
            'secret_key' => 'fonepay-test-secret',
        ])),
        'connectips' => new ConnectipsDriver(new DriverConfig('connectips', [
            'environment' => 'sandbox',
            'merchant_id' => '550',
            'app_id' => 'MER-550-APP-1',
            'app_name' => 'Capability Test',
            'password' => 'api-password',
            'certificate_path' => $connectipsFixture,
            'certificate_password' => 'test-password',
        ])),
        'stripe' => new StripeDriver(new DriverConfig('stripe', [
            'secret_key' => 'sk_test_capabilities',
        ])),
        default => throw new InvalidArgumentException("Unknown gateway [{$gateway}]."),
    };
}

it('enforces the documented capability matrix per driver', function (string $gateway, array $expected, bool $refunds): void {
    $driver = capabilityMatrixDriver($gateway);
    $capabilities = $driver->capabilities();

    expect($driver->name())->toBe($gateway)
        ->and($capabilities)->toBeInstanceOf(Capabilities::class)
        ->and($capabilities->toArray())->toBe($expected)
        ->and($driver->supports(Capability::REFUNDS))->toBe($refunds)
        ->and($driver->supports(Capability::PARTIAL_REFUNDS))->toBe($refunds)
        ->and($driver->supports(Capability::STATUS_LOOKUP))->toBeTrue()
        ->and($driver->supports('unknown'))->toBeFalse()
        ->and($driver instanceof SupportsRefunds)->toBe($refunds);
})->with([
    'esewa' => [
        'esewa',
        ['refunds' => false, 'partial_refunds' => false, 'status_lookup' => true],
        false,
    ],
    'khalti' => [
        'khalti',
        ['refunds' => true, 'partial_refunds' => true, 'status_lookup' => true],
        true,
    ],
    'fonepay' => [
        'fonepay',
        ['refunds' => false, 'partial_refunds' => false, 'status_lookup' => true],
        false,
    ],
    'connectips' => [
        'connectips',
        ['refunds' => false, 'partial_refunds' => false, 'status_lookup' => true],
        false,
    ],
    'stripe' => [
        'stripe',
        ['refunds' => true, 'partial_refunds' => true, 'status_lookup' => true],
        true,
    ],
]);

it('removes legacy qr and webhook capability contracts', function (): void {
    expect(class_exists('Novasemantics\\Payngin\\Contracts\\SupportsQr'))->toBeFalse()
        ->and(class_exists('Novasemantics\\Payngin\\Contracts\\SupportsWebhooks'))->toBeFalse();
});

it('rejects unsupported capabilities through the gateway contract', function (): void {
    $esewa = capabilityMatrixDriver('esewa');
    $khalti = capabilityMatrixDriver('khalti');
    $fonepay = capabilityMatrixDriver('fonepay');
    $connectips = capabilityMatrixDriver('connectips');
    $stripe = capabilityMatrixDriver('stripe');

    expect($khalti)->toBeInstanceOf(SupportsRefunds::class)
        ->and($stripe)->toBeInstanceOf(SupportsRefunds::class)
        ->and($esewa)->not->toBeInstanceOf(SupportsRefunds::class)
        ->and($fonepay)->not->toBeInstanceOf(SupportsRefunds::class)
        ->and($connectips)->not->toBeInstanceOf(SupportsRefunds::class)
        ->and($esewa->supports('qr'))->toBeFalse()
        ->and($esewa->supports('webhooks'))->toBeFalse()
        ->and($khalti->supports('qr'))->toBeFalse()
        ->and($khalti->supports('webhooks'))->toBeFalse();
});

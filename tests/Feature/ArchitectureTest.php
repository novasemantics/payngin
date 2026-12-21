<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * @return array<string, string>
 */
function architectureSourceFiles(): array
{
    $finder = Finder::create()->files()->in(architectureRoot().'/src')->name('*.php')->sortByName();

    $files = [];

    foreach ($finder as $file) {
        $files[$file->getRelativePathname()] = $file->getContents();
    }

    return $files;
}

function architectureRoot(): string
{
    return dirname(__DIR__, 2);
}

it('declares strict types in every source file', function (): void {
    $missing = [];

    foreach (architectureSourceFiles() as $path => $contents) {
        if (! str_contains($contents, 'declare(strict_types=1);')) {
            $missing[] = $path;
        }
    }

    expect($missing)->toBe([]);
});

it('never calls env() outside config', function (): void {
    $offenders = [];

    foreach (architectureSourceFiles() as $path => $contents) {
        if (preg_match('/\benv\s*\(/', $contents) === 1) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});

it('keeps source free of floats and bcmath', function (): void {
    $offenders = [];

    foreach (architectureSourceFiles() as $path => $contents) {
        if (preg_match('/\(float\)|\bfloatval\b|\bdoubleval\b|\bnumber_format\s*\(|\bbc(?:add|sub|mul|div|mod|pow|sqrt)\s*\(/i', $contents) === 1) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});

it('does not use dangerous functions in source', function (): void {
    $offenders = [];

    foreach (architectureSourceFiles() as $path => $contents) {
        if (preg_match('/\b(eval|exec|shell_exec|system|passthru|proc_open|popen)\s*\(/', $contents) === 1) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});

it('marks all data objects final and readonly', function (): void {
    $finder = Finder::create()->files()->in(architectureRoot().'/src/Data')->name('*.php');
    $offenders = [];

    foreach ($finder as $file) {
        $class = 'Novasemantics\\Payngin\\Data\\'.$file->getBasename('.php');

        if (! class_exists($class)) {
            $offenders[] = $class.' (missing)';

            continue;
        }

        $reflection = new ReflectionClass($class);

        if (! $reflection->isFinal() || ! $reflection->isReadOnly()) {
            $offenders[] = $class;
        }
    }

    expect($offenders)->toBe([]);
});

it('keeps the expected stateless data transfer objects', function (): void {
    $expected = [
        'Capabilities',
        'Customer',
        'Initiation',
        'PaymentRequest',
        'PaymentResult',
        'RefundRequest',
        'RefundResult',
    ];

    foreach ($expected as $class) {
        expect(class_exists('Novasemantics\\Payngin\\Data\\'.$class))->toBeTrue();
    }
});

it('removes database, routing, and stateful feature layers', function (): void {
    $root = architectureRoot();
    $removedDirectories = [
        'src/Models',
        'src/Http',
        'src/Actions',
        'src/Events',
        'src/Console',
        'src/Concerns',
    ];

    $existingDirectories = array_values(array_filter(
        $removedDirectories,
        static fn (string $directory): bool => is_dir($root.'/'.$directory),
    ));

    expect($existingDirectories)->toBe([]);

    $migrationFiles = array_values(glob($root.'/database/migrations/*.php') ?: []);
    $factoryFiles = array_values(glob($root.'/database/factories/*.php') ?: []);
    $routeFiles = array_values(glob($root.'/routes/*.php') ?: []);

    expect($migrationFiles)->toBe([])
        ->and($factoryFiles)->toBe([])
        ->and($routeFiles)->toBe([]);
});

it('removes deleted data, contract, support, and exception classes', function (): void {
    $root = architectureRoot();
    $removedFiles = [
        'src/Data/QrRequest.php',
        'src/Data/QrResult.php',
        'src/Data/WebhookEvent.php',
        'src/Data/CallbackOutcome.php',
        'src/Data/VerificationResult.php',
        'src/Contracts/SupportsQr.php',
        'src/Contracts/SupportsWebhooks.php',
        'src/Support/PaymentStateMachine.php',
        'src/Support/Redactor.php',
        'src/Support/CallbackUrlResolver.php',
        'src/Support/AttemptReference.php',
        'src/Exceptions/PaymentMismatchException.php',
        'src/Exceptions/InvalidStateTransitionException.php',
        'src/Exceptions/RefundAmountExceedsPaymentException.php',
        'src/Exceptions/InvalidWebhookSignatureException.php',
        'src/Exceptions/CallbackUrlNotConfiguredException.php',
        'src/Exceptions/PaymentNotFoundForCallbackException.php',
    ];

    $existingFiles = array_values(array_filter(
        $removedFiles,
        static fn (string $path): bool => file_exists($root.'/'.$path),
    ));

    expect($existingFiles)->toBe([]);
});

it('keeps driver code free of qr and webhook features', function (): void {
    $finder = Finder::create()->files()->in(architectureRoot().'/src/Drivers')->name('*.php');
    $offenders = [];

    foreach ($finder as $file) {
        if (preg_match('/\b(?:qr|webhooks?)\b/i', $file->getContents()) === 1) {
            $offenders[] = $file->getRelativePathname();
        }
    }

    expect($offenders)->toBe([]);
});

it('removes legacy keys from the package config', function (): void {
    $config = require architectureRoot().'/config/payngin.php';

    expect($config)->toBeArray();

    foreach (['http', 'drivers'] as $expectedKey) {
        expect(array_key_exists($expectedKey, $config))->toBeTrue();
    }

    foreach (['drivers', 'http'] as $nestedKey) {
        expect($config[$nestedKey])->toBeArray();
    }

    $keys = [];
    $collect = static function (array $data) use (&$collect, &$keys): void {
        foreach ($data as $key => $value) {
            $keys[] = (string) $key;

            if (is_array($value)) {
                $collect($value);
            }
        }
    };
    $collect($config);

    foreach (['default', 'currency', 'routes', 'database', 'reconcile', 'log', 'qr', 'webhook', 'webhooks', 'redirects'] as $forbidden) {
        expect(in_array($forbidden, $keys, true))->toBeFalse();
    }
});

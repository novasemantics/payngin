<?php

declare(strict_types=1);

namespace Novasemantics\Payngin;

use Illuminate\Support\ServiceProvider;

class PaynginServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/payngin.php', 'payngin');

        $this->app->singleton(Payngin::class, function ($app): Payngin {
            return new Payngin($app);
        });

        $this->app->alias(Payngin::class, 'payngin');
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'payngin');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/payngin.php' => config_path('payngin.php'),
            ], 'payngin-config');
        }
    }
}

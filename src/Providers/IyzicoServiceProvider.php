<?php

namespace Webkul\Iyzico\Providers;

use Illuminate\Support\ServiceProvider;

class IyzicoServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../Routes/shop-routes.php');

        $this->loadRoutesFrom(__DIR__.'/../Routes/admin-routes.php');

        $this->loadTranslationsFrom(__DIR__.'/../Resources/lang', 'iyzico');

        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'iyzico');

        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        $this->publishes([__DIR__.'/../Resources/assets' => public_path('vendor/iyzico')], 'iyzico-assets');

        $this->app->booted(function () {
            if ($this->app->runningInConsole()) {
                return;
            }

            try {
                if (core()->getConfigData('sales.payment_methods.iyzico.sandbox')) {
                    $this->mergeConfigFrom(
                        dirname(__DIR__).'/Config/menu.php', 'menu.admin'
                    );
                }
            } catch (\Throwable $e) {
                // Skip menu merge when database/configuration is not yet initialized.
            }
        });

        $this->app->register(EventServiceProvider::class);
    }

    /**
     * Register services.
     */
    public function register(): void
    {
        $this->registerConfig();

        $this->app->bind(
            \Webkul\Iyzico\Contracts\IyzicoTransaction::class,
            \Webkul\Iyzico\Models\IyzicoTransaction::class
        );
    }

    /**
     * Register package config.
     */
    protected function registerConfig(): void
    {
        $this->mergeConfigFrom(
            dirname(__DIR__).'/Config/paymentmethods.php', 'payment_methods'
        );

        $this->mergeConfigFrom(
            dirname(__DIR__).'/Config/system.php', 'core'
        );
    }
}

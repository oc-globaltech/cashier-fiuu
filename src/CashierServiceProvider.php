<?php

namespace OcGlobalTech\CashierFiuu;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use OcGlobalTech\CashierFiuu\Console\ChargeRenewalsCommand;
use OcGlobalTech\CashierFiuu\Console\CheckCommand;
use OcGlobalTech\CashierFiuu\Http\Middleware\Subscribed;

class CashierServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cashier-fiuu.php', 'cashier-fiuu');

        $this->app->singleton(Fiuu::class, fn () => new Fiuu);
    }

    public function boot(): void
    {
        $this->registerRoutes();
        $this->registerMiddleware();
        $this->registerMigrations();
        $this->registerPublishing();
        $this->registerCommands();
    }

    /**
     * Fiuu's webhooks are posted by Fiuu, not by a browser, so these routes are
     * registered without the web middleware group and never see a CSRF token.
     */
    protected function registerRoutes(): void
    {
        if (! Cashier::$registersRoutes) {
            return;
        }

        Route::group([], function () {
            $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        });
    }

    protected function registerMiddleware(): void
    {
        // The application's own middleware of that name wins.
        if (! isset(Route::getMiddleware()['subscribed'])) {
            Route::aliasMiddleware('subscribed', Subscribed::class);
        }
    }

    protected function registerMigrations(): void
    {
        if (Cashier::$runsMigrations && $this->app->runningInConsole()) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }
    }

    protected function registerPublishing(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/cashier-fiuu.php' => $this->app->configPath('cashier-fiuu.php'),
        ], 'cashier-fiuu-config');

        $this->publishes([
            __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
        ], 'cashier-fiuu-migrations');

        // For an application that owns its subscriptions table, or keeps the
        // customer's card details somewhere else.
        $this->publishes([
            __DIR__.'/../database/migrations/2024_01_01_000003_create_transactions_table.php' => $this->app->databasePath('migrations/2024_01_01_000003_create_transactions_table.php'),
            __DIR__.'/../database/migrations/2024_01_01_000004_add_refund_columns.php' => $this->app->databasePath('migrations/2024_01_01_000004_add_refund_columns.php'),
        ], 'cashier-fiuu-transactions');
    }

    protected function registerCommands(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([ChargeRenewalsCommand::class, CheckCommand::class]);
        }
    }
}

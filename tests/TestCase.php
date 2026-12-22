<?php

namespace OcGlobalTech\CashierFiuu\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Schema;
use OcGlobalTech\CashierFiuu\Billable;
use OcGlobalTech\CashierFiuu\Cashier;
use OcGlobalTech\CashierFiuu\CashierServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        // CI freezes the clock on an awkward date to catch tests that only
        // pass because time moves on, or because today is not a month end.
        if ($now = getenv('CASHIER_TEST_NOW')) {
            \Carbon\Carbon::setTestNow($now);
        }

        parent::setUp();

        $this->useModels();

        // Unlike SQLite's, this database outlives the test.
        if (getenv('CASHIER_TEST_PGSQL_URL')) {
            Schema::dropAllTables();
        }

        $this->createCustomerTable();

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    protected function useModels(): void
    {
        Cashier::useCustomerModel(User::class);
    }

    protected function createCustomerTable(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->timestamps();
        });
    }

    protected function getPackageProviders($app): array
    {
        return [CashierServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        // Everything in the Postgres database is dropped before every test.
        $app['config']->set('database.connections.testing', getenv('CASHIER_TEST_PGSQL_URL') ? [
            'driver' => 'pgsql',
            'url' => getenv('CASHIER_TEST_PGSQL_URL'),
            'prefix' => '',
        ] : [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        $app['config']->set('cashier-fiuu.merchant_id', 'ACME');
        $app['config']->set('cashier-fiuu.verify_key', 'f5bb0c8de146c67b44babbf4e6584cc0');
        $app['config']->set('cashier-fiuu.secret_key', 'top-secret-key');
        $app['config']->set('cashier-fiuu.currency', 'MYR');
        $app['config']->set('cashier-fiuu.currency_locale', 'en_MY');
    }

    protected function createUser(array $attributes = []): User
    {
        return User::create(array_merge([
            'name' => 'Ali Muhammad',
            'email' => 'ali@example.com',
            'phone' => '0163331111',
        ], $attributes));
    }
}

class User extends Authenticatable
{
    use Billable;

    protected $table = 'users';

    protected $guarded = [];

    protected $casts = [
        'trial_ends_at' => 'datetime',
    ];
}

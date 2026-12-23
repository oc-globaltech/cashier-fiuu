<?php

namespace OcGlobalTech\CashierFiuu\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use OcGlobalTech\CashierFiuu\Billable;
use OcGlobalTech\CashierFiuu\Cashier;
use OcGlobalTech\CashierFiuu\CashierServiceProvider;
use OcGlobalTech\CashierFiuu\Fiuu;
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

    /**
     * Post a notification as Fiuu would, and answer the question that follows.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>|null  $answer  what differs from the notification; null leaves the question to the test's own fakes
     */
    protected function fiuuPosts(string $route, array $payload, ?array $answer = []): TestResponse
    {
        $fiuu = app(Fiuu::class);

        if ($answer !== null) {
            $answer = $this->confirmation($payload, $answer);

            // Not through Http::fake(): Laravel calls every fake for every
            // request, so the ones a test sets up would see this question too.
            $this->app->instance(Fiuu::class, new class($answer) extends Fiuu
            {
                public function __construct(protected array $answer)
                {
                }

                public function requery(string $transactionId, string $amount): array
                {
                    return $this->answer;
                }
            });
        }

        try {
            return $this->post(route($route), $payload);
        } finally {
            $this->app->instance(Fiuu::class, $fiuu);
        }
    }

    /**
     * What Fiuu says when asked about a notification it sent, signed.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    protected function confirmation(array $payload, array $fields = []): array
    {
        $answer = $fields + [
            'StatCode' => $payload['status'], 'TranID' => $payload['tranID'], 'OrderID' => $payload['orderid'],
            'Domain' => 'ACME', 'Amount' => $payload['amount'], 'Currency' => $payload['currency'],
        ] + (array) json_decode($payload['extraP'] ?? '', true);

        return $answer + ['VrfKey' => md5(
            $answer['Amount'].'top-secret-key'.$answer['Domain'].$answer['TranID'].$answer['StatCode']
        )];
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
        $app['config']->set('cashier-fiuu.requery_pause', 0);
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

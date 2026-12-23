<?php

namespace OcGlobalTech\CashierFiuu\Tests;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use OcGlobalTech\CashierFiuu\Cashier;
use OcGlobalTech\CashierFiuu\CashierServiceProvider;

/**
 * What an application meets when it moves to 2.0, or runs beside laravel/cashier.
 */
class UpgradeTest extends TestCase
{
    public function test_the_check_fails_on_a_config_file_that_is_no_longer_read(): void
    {
        $this->artisan('cashier:check', ['--offline' => true, '--without-renewals' => true])->assertSuccessful();

        // What laravel/cashier keeps under the same name is none of our business.
        config()->set('cashier', ['key' => 'pk_test', 'currency' => 'usd']);
        $this->artisan('cashier:check', ['--offline' => true, '--without-renewals' => true])->assertSuccessful();

        config()->set('cashier', ['merchant_id' => null, 'path' => 'billing']);
        $this->artisan('cashier:check', ['--offline' => true, '--without-renewals' => true])
            ->expectsOutputToContain('config/cashier.php')
            ->assertFailed();
    }

    public function test_the_check_fails_on_old_variable_names_and_missing_tables(): void
    {
        $check = fn () => $this->artisan('cashier:check', ['--offline' => true, '--without-renewals' => true]);
        $directory = sys_get_temp_dir().'/cashier-fiuu-'.getmypid();
        mkdir($directory);
        $this->app->useConfigPath($directory);

        try {
            file_put_contents("{$directory}/cashier-fiuu.php", "<?php return ['path' => env('CASHIER_PATH')];");
            $check()->expectsOutputToContain('CASHIER_PATH')->assertFailed();

            copy(__DIR__.'/../config/cashier-fiuu.php', "{$directory}/cashier-fiuu.php");
            $check()->assertSuccessful();
        } finally {
            unlink("{$directory}/cashier-fiuu.php");
            rmdir($directory);
        }

        Schema::rename('transactions', 'elsewhere');

        try {
            $check()->expectsOutputToContain('table is missing')->assertFailed();
        } finally {
            Schema::rename('elsewhere', 'transactions');
        }
    }

    public function test_the_check_still_wants_renewals_scheduled_by_default(): void
    {
        $this->artisan('cashier:check', ['--offline' => true])->assertFailed();
    }

    public function test_the_applications_own_subscribed_middleware_is_kept(): void
    {
        Route::aliasMiddleware('subscribed', self::class);

        (new CashierServiceProvider($this->app))->boot();

        $this->assertSame(self::class, Route::getMiddleware()['subscribed']);
    }

    public function test_money_only_held_is_not_an_invoice(): void
    {
        $fake = Cashier::fake();
        $user = $this->createUser();

        $hold = $user->authorize(5000)->transaction();
        $fake->settle($hold);

        $this->assertCount(0, $user->invoices());
        $this->assertNull($user->findInvoice($hold->order_id));

        $hold->refresh()->capture();
        $this->assertCount(1, $user->invoices());
    }

    public function test_the_fake_answers_a_requery_and_a_void(): void
    {
        $fake = Cashier::fake();
        $user = $this->createUser();

        // Nobody paid this one, so asking about it must not deliver anything.
        $unpaid = $user->newSubscription('default', 'pro')->price(2900)->monthly()->checkout()->transaction();
        $this->assertFalse($unpaid->reconcile());
        $this->travel(3)->hours();
        $this->assertTrue($unpaid->refresh()->reconcile());
        $this->assertFalse($user->fresh()->subscribed());

        $charge = $user->forceFill(['fiuu_token' => 'tok_1'])->charge(5000);
        $this->assertTrue($charge->reconcile());
        $this->assertTrue($charge->refresh()->paid());

        $payment = $user->checkout(5000)->transaction();
        $fake->settle($payment);
        $payment->refresh()->void();

        $this->assertTrue($payment->refunds()->sole()->paid());
        $this->assertSame(0, $payment->refresh()->refundable());
    }
}

<?php

namespace OcGlobalTech\CashierFiuu\Tests;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use OcGlobalTech\CashierFiuu\Cashier;
use OcGlobalTech\CashierFiuu\Subscription;
use OcGlobalTech\CashierFiuu\Transaction;

/**
 * The same billing, with a UUID for every key.
 */
class UuidModelTest extends CustomerModelTest
{
    protected function useModels(): void
    {
        Cashier::useCustomerModel(UuidCustomer::class);
        Cashier::useSubscriptionModel(UuidSubscription::class);
        Cashier::useTransactionModel(UuidTransaction::class);
    }

    protected function createCustomerTable(): void
    {
        Schema::create('billing_customers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        Cashier::useSubscriptionModel(Subscription::class);
        Cashier::useTransactionModel(Transaction::class);
    }

    public function test_the_migrations_give_every_key_the_models_type(): void
    {
        $transaction = $this->createCustomer()->newSubscription('default', 'pro')
            ->price(2900)->monthly()->checkout()->transaction();

        $this->assertTrue(Str::isUuid($transaction->id));
        $this->assertTrue(Str::isUuid($transaction->subscription->id));

        // Laravel 10 cannot read a column's type without doctrine/dbal.
        if (version_compare($this->app->version(), '11', '<')) {
            return;
        }

        foreach (['transactions' => ['id', 'uuid_customer_id', 'subscription_id', 'parent_id'], 'subscriptions' => ['id', 'uuid_customer_id']] as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertContains(Schema::getColumnType($table, $column), ['uuid', 'varchar', 'string'], "{$table}.{$column}");
            }
        }
    }
}

class UuidCustomer extends BillingCustomer
{
    use HasUuids;

    protected $table = 'billing_customers';
}

class UuidSubscription extends Subscription
{
    use HasUuids;

    protected $table = 'subscriptions';
}

class UuidTransaction extends Transaction
{
    use HasUuids;

    protected $table = 'transactions';
}

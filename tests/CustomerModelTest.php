<?php

namespace OcGlobalTech\CashierFiuu\Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use OcGlobalTech\CashierFiuu\Billable;
use OcGlobalTech\CashierFiuu\Cashier;
use OcGlobalTech\CashierFiuu\Transaction;

/**
 * Billing a model that is not App\Models\User, on tables built for it.
 */
class CustomerModelTest extends TestCase
{
    protected function useModels(): void
    {
        Cashier::useCustomerModel(BillingCustomer::class);
    }

    protected function createCustomerTable(): void
    {
        Schema::create('billing_customers', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
        });
    }

    public function test_a_subscription_starts_renews_and_refunds(): void
    {
        $fiuu = Cashier::fake();
        $customer = $this->createCustomer();

        $first = $customer->newSubscription('default', 'pro')->price(2900)->monthly()->checkout()->transaction();
        $fiuu->settle($first, 'TK_1');

        $subscription = $customer->subscriptions()->sole();
        $this->assertTrue($subscription->active());
        $this->assertTrue($subscription->owner->is($customer));

        $renewal = $subscription->charge();
        $fiuu->settle($renewal);
        $renewal->refresh()->refund(1000);

        $refund = $renewal->refunds()->sole();

        $this->assertTrue($refund->parent->is($renewal));
        $this->assertTrue($refund->subscription->is($subscription));
        $this->assertCount(3, $subscription->transactions);

        foreach ([$first, $renewal, $refund] as $transaction) {
            $this->assertTrue($transaction->refresh()->owner->is($customer));
        }

        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'Recurring')
            && str_contains(urldecode($request->body()), '|'.$customer->getKey()));
    }

    public function test_a_voided_charge_keeps_its_owner(): void
    {
        Http::fake(['*' => Http::response(['StatCode' => '00'])]);

        $customer = $this->createCustomer();

        $charge = $customer->transactions()->create([
            'order_id' => 'ord-1',
            'fiuu_id' => '77001',
            'type' => Transaction::TYPE_CHARGE,
            'status' => Transaction::STATUS_PAID,
            'amount' => 5000,
            'currency' => 'MYR',
        ]);

        $charge->void();

        $this->assertTrue($charge->refunds()->sole()->owner->is($customer));
    }

    protected function createCustomer(): Model
    {
        return Cashier::$customerModel::create();
    }
}

class BillingCustomer extends Model
{
    use Billable;

    protected $guarded = [];
}

<?php

namespace OcGlobalTech\CashierFiuu\Tests;

use Illuminate\Support\Facades\Route;
use OcGlobalTech\CashierFiuu\Cashier;
use OcGlobalTech\CashierFiuu\Subscription;
use OcGlobalTech\CashierFiuu\Transaction;

class PastDueTest extends TestCase
{
    protected function tearDown(): void
    {
        Cashier::deactivatePastDue(false);

        parent::tearDown();
    }

    protected function subscription(string $status): Subscription
    {
        return $this->createUser()->subscriptions()->create([
            'type' => 'default', 'plan' => 'pro', 'fiuu_status' => $status, 'amount' => 2900, 'currency' => 'MYR',
            'interval' => 'month', 'interval_count' => 1, 'quantity' => 1, 'next_billing_at' => now()->addDay(),
        ]);
    }

    protected function hasAccess(Subscription $subscription): array
    {
        $user = $subscription->owner->fresh();
        $subscription->refresh();

        return array_unique([
            $subscription->valid(),
            $subscription->active() || $subscription->onGracePeriod(),
            Subscription::query()->active()->exists() || $subscription->onGracePeriod(),
            $user->subscribed(),
            $user->subscribed('default', 'pro'),
            $user->subscribedToPlan('pro'),
            $user->onPlan('pro'),
            $this->actingAs($user)->get('/members')->status() === 200,
        ]);
    }

    public function test_every_access_check_follows_the_past_due_setting(): void
    {
        Route::get('/members', fn () => 'in')->middleware('subscribed');
        $subscription = $this->subscription(Subscription::STATUS_PAST_DUE);

        $this->assertSame([true], $this->hasAccess($subscription));

        Cashier::deactivatePastDue();
        $this->assertSame([false], $this->hasAccess($subscription));

        // Still retried, and back once it is paid.
        $this->travel(2)->days();
        $this->assertTrue($subscription->dueForRenewal());
        $this->assertSame(1, Subscription::query()->dueForRenewal()->count());

        $subscription->update(['fiuu_status' => Subscription::STATUS_ACTIVE]);
        $this->assertSame([true], $this->hasAccess($subscription));
    }

    public function test_canceling_does_not_give_a_past_due_customer_access_back(): void
    {
        Route::get('/members', fn () => 'in')->middleware('subscribed');
        Cashier::deactivatePastDue();

        foreach ([fn ($s) => $s->cancel(), fn ($s) => $s->cancelAt(now()->addMonth())] as $cancel) {
            Subscription::query()->delete();
            User::query()->delete();
            $subscription = $this->subscription(Subscription::STATUS_PAST_DUE);
            $cancel($subscription);

            $this->assertSame([false], $this->hasAccess($subscription));

            try {
                $subscription->resume();
                $this->fail('Resumed without paying.');
            } catch (\LogicException) {
            }
        }
    }

    public function test_the_latest_payment_and_whether_one_is_missing(): void
    {
        $subscription = $this->subscription(Subscription::STATUS_ACTIVE);
        $user = $subscription->owner;

        $this->assertNull($subscription->latestPayment());
        $this->assertFalse($user->hasIncompletePayment());
        $this->assertFalse($user->hasIncompletePayment('other'));

        foreach ([Transaction::STATUS_PAID => 'checkout', Transaction::STATUS_FAILED => 'recurring', Transaction::STATUS_PENDING => 'refund'] as $status => $type) {
            $subscription->transactions()->create([
                'user_id' => $user->id, 'order_id' => $type, 'type' => $type, 'status' => $status, 'amount' => 2900, 'currency' => 'MYR',
            ]);
        }

        $this->assertTrue($subscription->latestPayment()->isFailed());

        foreach ([Subscription::STATUS_PAST_DUE, Subscription::STATUS_INCOMPLETE] as $status) {
            $subscription->update(['fiuu_status' => $status]);
            $this->assertTrue($user->fresh()->hasIncompletePayment());
        }
    }
}

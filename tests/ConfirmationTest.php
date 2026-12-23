<?php

namespace OcGlobalTech\CashierFiuu\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use OcGlobalTech\CashierFiuu\Events\PaymentPaidLate;
use OcGlobalTech\CashierFiuu\Events\PaymentUnresolved;
use OcGlobalTech\CashierFiuu\Fiuu;
use OcGlobalTech\CashierFiuu\Subscription;
use OcGlobalTech\CashierFiuu\Transaction;

/**
 * Payments Fiuu could not confirm at once, or confirmed after the fact.
 */
class ConfirmationTest extends TestCase
{
    protected function subscription(array $overrides = [], ?User $user = null): Subscription
    {
        $user ??= $this->createUser(['fiuu_token' => 'tok_123']);

        return $user->subscriptions()->create(array_merge([
            'type' => 'default', 'plan' => 'pro', 'fiuu_status' => Subscription::STATUS_ACTIVE,
            'fiuu_token' => $user->fiuu_token, 'amount' => 2900, 'currency' => 'MYR',
            'interval' => 'month', 'interval_count' => 1, 'quantity' => 1,
            'next_billing_at' => now()->subDay(),
        ], $overrides));
    }

    protected function pendingRenewal(Subscription $subscription, array $overrides = []): Transaction
    {
        return $subscription->transactions()->create(array_merge([
            'user_id' => $subscription->user_id, 'order_id' => 'sub-'.Str::random(8),
            'fiuu_id' => '77001', 'type' => Transaction::TYPE_RECURRING,
            'status' => Transaction::STATUS_PENDING, 'amount' => 2900, 'currency' => 'MYR',
        ], $overrides));
    }

    /** A subscription whose first payment cleared a month ago. */
    protected function paidSubscription(array $overrides = []): Subscription
    {
        $subscription = $this->subscription($overrides);

        $subscription->transactions()->create([
            'user_id' => $subscription->user_id, 'order_id' => 'sub-'.Str::random(8), 'type' => Transaction::TYPE_CHECKOUT,
            'status' => Transaction::STATUS_PAID, 'amount' => 2900, 'currency' => 'MYR',
        ])->forceFill(['created_at' => now()->subMonths(4)])->save();

        return $subscription;
    }

    /** @return array<string, mixed> a notification signed as Fiuu signs it */
    protected function notice(Transaction $transaction, string $status = '00', array $extra = []): array
    {
        $payload = array_merge([
            'nbcb' => '1', 'tranID' => (string) ($transaction->fiuu_id ?: '77001'), 'orderid' => $transaction->order_id,
            'status' => $status, 'domain' => 'ACME', 'amount' => app(Fiuu::class)->formatAmount($transaction->amount),
            'currency' => $transaction->currency, 'appcode' => 'A1', 'paydate' => '2026-01-01 12:00:00',
        ], $extra);

        $payload['skey'] = app(Fiuu::class)->notificationSkey($payload, $transaction->notificationKey());

        return $payload;
    }

    protected function notify(Transaction $transaction, string $status = '00', array $extra = [])
    {
        return $this->fiuuPosts('cashier.notify', $this->notice($transaction, $status, $extra));
    }

    /** Fiuu's answer about the payment a notice is for, as q_by_tid or q_by_oid signs it. */
    protected function answer($request, array $notice, array $fields = []): array
    {
        $answer = $this->confirmation($notice, $fields);

        if (isset($request['oID'])) {
            $answer['VrfKey'] = md5($answer['Amount'].'top-secret-key'.'ACME'.$answer['OrderID'].$answer['StatCode']);
        }

        return $answer;
    }

    protected function assertRenewed(bool $renewed): void
    {
        Event::assertDispatched(PaymentPaidLate::class, fn (PaymentPaidLate $event) => $event->renewed === $renewed);
    }

    /**
     * Fiuu's documentation lists the card only for the lookup by order ID.
     */
    public function test_the_card_is_asked_for_by_order_when_the_payment_lookup_lacks_it(): void
    {
        $transaction = $this->createUser()->newSubscription('default', 'pro')->price(2900)->monthly()->checkout()->transaction();
        $notice = $this->notice($transaction, '00', ['extraP' => '{"token":"tok_chosen"}']);
        $card = ['token' => 'tok_real', 'ccbrand' => 'Visa', 'cclast4' => '4242'];
        $order = Http::response('', 503);

        Http::fake(function ($request) use ($notice, $card, &$order) {
            return isset($request['oID']) ? $order : Http::response($this->answer($request, $notice, ['token' => null]));
        });

        // The card would be lost for good, so the payment waits for it.
        $this->fiuuPosts('cashier.notify', $notice, null)->assertServerError();
        $this->assertTrue($transaction->refresh()->pending());

        $order = Http::response($this->answer(['oID' => 1], $notice, $card));
        $this->fiuuPosts('cashier.notify', $notice, null)->assertOk();

        $this->assertSame('tok_real', $transaction->refresh()->owner->fiuu_token);
        $this->assertSame('tok_real', $transaction->subscription->fiuu_token);
    }

    public function test_a_card_from_another_payment_on_the_order_is_not_taken(): void
    {
        $transaction = $this->createUser()->checkout(2900)->transaction();
        $notice = $this->notice($transaction, '00', ['extraP' => '{"token":"tok_chosen"}']);

        Http::fake(fn ($request) => Http::response($this->answer($request, $notice, isset($request['oID'])
            ? ['token' => 'tok_other', 'TranID' => '99999']
            : ['token' => null])));

        $this->fiuuPosts('cashier.notify', $notice, null)->assertOk();

        $this->assertTrue($transaction->refresh()->paid());
        $this->assertNull($transaction->owner->fiuu_token);
    }

    public function test_replaying_a_mismatched_payment_asks_fiuu_only_once(): void
    {
        $transaction = $this->createUser()->checkout(2900)->transaction();
        $notice = $this->notice($transaction, '00', ['amount' => '2.00']);
        Http::fake(fn ($request) => Http::response($this->answer($request, $notice)));

        foreach (range(1, 5) as $replay) {
            $this->fiuuPosts('cashier.notify', $notice, null)->assertOk();
        }

        $this->assertTrue($transaction->refresh()->failed());
        Http::assertSentCount(1);
    }

    public function test_a_payment_fiuu_reported_is_not_written_off_for_want_of_an_answer(): void
    {
        $transaction = $this->createUser()->newSubscription('default', 'pro')->price(2900)->monthly()->checkout()->transaction();
        $notice = $this->notice($transaction);
        $up = false;

        Http::fake(function ($request) use ($notice, &$up) {
            return Http::response($up ? $this->answer($request, $notice, ['token' => 'tok_real']) : ['error' => 'Too many requests']);
        });

        $this->fiuuPosts('cashier.notify', $notice, null)->assertServerError();

        $this->travel(25)->hours();
        $this->artisan('cashier:renew');
        $this->assertTrue($transaction->refresh()->pending());

        $up = true;
        $this->artisan('cashier:renew')->assertSuccessful();
        $this->assertTrue($transaction->refresh()->paid());
        $this->assertTrue($transaction->subscription->active());
        $this->assertSame('tok_real', $transaction->subscription->fiuu_token);
    }

    /**
     * The customer would otherwise be charged for the same month again.
     */
    public function test_a_late_payment_reported_while_fiuu_was_down_is_found(): void
    {
        $subscription = $this->paidSubscription();
        $first = $this->pendingRenewal($subscription);
        $this->notify($first, '11')->assertOk();

        $notice = $this->notice($first);
        $up = false;
        Http::fake(function ($request) use ($notice, &$up) {
            return $up ? Http::response($this->answer($request, $notice)) : Http::response('', 503);
        });

        $this->fiuuPosts('cashier.notify', $notice, null)->assertServerError();
        $this->assertTrue($first->refresh()->failed());

        Event::fake([PaymentPaidLate::class]);
        $up = true;
        $this->travel(25)->hours();
        $this->artisan('cashier:renew')->assertSuccessful();

        $this->assertTrue($first->refresh()->paid());
        $this->assertRenewed(true);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'Recurring'));
    }

    public function test_a_reported_payment_fiuu_then_denies_is_not_asked_about_for_ever(): void
    {
        $transaction = $this->createUser()->checkout(2900)->transaction();
        $notice = $this->notice($transaction);
        $asked = 0;
        Http::fake(function ($request) use ($notice, &$asked) {
            $asked++;

            return Http::response($this->answer($request, $notice, ['StatCode' => '11']));
        });

        $this->fiuuPosts('cashier.notify', $notice, null)->assertServerError();

        foreach (range(1, 3) as $day) {
            $this->travel(1)->days();
            $this->artisan('cashier:renew')->assertSuccessful();
        }

        $this->assertTrue($transaction->refresh()->failed());
        $this->assertSame(2, $asked);
    }

    public function test_a_sale_fiuu_only_holds_stays_pending_until_it_is_released(): void
    {
        $transaction = $this->createUser()->checkout(2900)->transaction();
        $notice = $this->notice($transaction);
        $state = ['StatName' => 'authorized'];
        Http::fake(function ($request) use ($notice, &$state) {
            return Http::response($this->answer($request, $notice, $state));
        });

        foreach (range(1, 3) as $day) {
            $this->travel(1)->days();
            $this->artisan('cashier:renew')->assertSuccessful();
            $this->assertTrue($transaction->refresh()->pending());
        }

        $state = ['StatName' => 'release', 'StatCode' => '11'];
        $this->artisan('cashier:renew')->assertSuccessful();
        $this->assertTrue($transaction->refresh()->failed());
    }

    public function test_a_retry_refused_after_the_late_payment_leaves_the_paid_period_alone(): void
    {
        Http::fake();
        $subscription = $this->paidSubscription();
        $first = $this->pendingRenewal($subscription);
        $this->notify($first, '11')->assertOk();

        $this->travel(1)->days();
        $retry = $this->pendingRenewal($subscription, ['fiuu_id' => '77002']);
        $this->notify($first)->assertOk();
        $this->notify($retry, '11')->assertOk();

        $this->assertTrue($subscription->refresh()->active());

        $this->travel(25)->hours();
        $this->artisan('cashier:renew')->assertSuccessful();
        Http::assertNothingSent();
    }

    /**
     * Only Fiuu's own refusal of the request says nothing about the card.
     */
    public function test_a_bank_refusal_that_names_the_merchant_counts(): void
    {
        Http::fake(['*' => Http::response([['status' => 'accepted', 'tranID' => 80001]])]);
        $subscription = $this->paidSubscription();

        foreach (range(1, 3) as $try) {
            $this->artisan('cashier:renew')->assertSuccessful();
            $this->notify($subscription->transactions()->pending()->sole(), '11', [
                'error_desc' => 'MERCHANT NOT EXIST-REJECTED', 'uncounted' => '1',
            ])->assertOk();
            $this->travel(25)->hours();
        }

        $this->assertTrue($subscription->refresh()->ended());
    }

    public function test_charging_a_canceled_subscription_buys_a_full_period(): void
    {
        Http::fake(['*' => Http::response([['status' => 'accepted', 'tranID' => 77001]])]);

        $grace = $this->paidSubscription(['next_billing_at' => now()->addDays(10)])->cancel();
        $endsAt = $grace->refresh()->ends_at;
        $this->notify($grace->charge())->assertOk();
        $this->assertTrue($grace->addInterval($endsAt)->equalTo($grace->refresh()->ends_at));
        $this->assertTrue($grace->canceled());

        // Ended three months ago, with an old billing date that falls tomorrow.
        $ended = $this->paidSubscription(
            ['next_billing_at' => now()->subMonthsNoOverflow(3)->addDay()],
            $this->createUser(['email' => 'b@example.com', 'fiuu_token' => 'tok_9'])
        )->cancel();
        $this->notify($ended->refresh()->charge())->assertOk();
        $this->assertTrue($ended->refresh()->active());
        $this->assertTrue($ended->next_billing_at->gt(now()->addDays(27)));
    }

    public function test_a_void_that_cannot_have_gone_through_frees_the_money(): void
    {
        foreach (['15' => 2900, '16' => 0] as $code => $refundable) {
            $payment = $this->createUser(['email' => "{$code}@example.com"])->transactions()->create([
                'order_id' => 'chk-'.$code, 'fiuu_id' => '77001', 'type' => Transaction::TYPE_CHECKOUT,
                'status' => Transaction::STATUS_PAID, 'amount' => 2900, 'currency' => 'MYR',
            ]);

            $reply = null;
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake(function () use (&$reply) {
                return $reply ? Http::response($reply) : throw new ConnectionException('timed out');
            });

            try {
                $payment->void();
                $this->fail('The first void should have timed out.');
            } catch (ConnectionException) {
            }

            $reply = ['StatCode' => (string) $code];
            $payment->void();

            $this->assertSame($refundable, $payment->refresh()->refundable(), (string) $code);
        }
    }

    public function test_a_late_renewal_keeps_the_billing_date(): void
    {
        config()->set('cashier-fiuu.retry_after', 7 * 1440);

        $this->travelTo($due = now()->startOfSecond());
        $subscription = $this->paidSubscription(['next_billing_at' => $due]);
        $renewal = $this->pendingRenewal($subscription);

        $this->notify($renewal, '11')->assertOk();
        $this->notify($renewal)->assertOk();

        $this->assertTrue($subscription->addInterval($due)->equalTo($subscription->refresh()->next_billing_at));
    }

    public function test_two_renewals_settling_at_once_buy_two_periods(): void
    {
        if (! getenv('CASHIER_TEST_PGSQL_URL')) {
            $this->markTestSkipped('Needs row locks, so Postgres.');
        }

        config()->set('database.connections.second', config('database.connections.testing'));

        $subscription = $this->paidSubscription();
        $first = $this->pendingRenewal($subscription);
        $blocked = false;

        // Another request reaches for the subscription while it is being moved.
        Transaction::saved(function (Transaction $saved) use ($first, $subscription, &$blocked) {
            if ($saved->is($first) && $saved->paid() && ! $blocked) {
                DB::connection('second')->statement("set lock_timeout = '100ms'");

                try {
                    DB::connection('second')->table('subscriptions')->where('id', $subscription->id)->update(['plan' => 'other']);
                } catch (\Illuminate\Database\QueryException) {
                    $blocked = true;
                }
            }
        });

        $this->notify($first)->assertOk();
        DB::purge('second');

        $this->assertTrue($blocked, 'The subscription was open to a second settlement.');
    }

    public function test_a_claim_on_another_orders_payment_is_dropped(): void
    {
        $transaction = $this->createUser()->checkout(2900)->transaction();
        $notice = $this->notice($transaction);

        Http::fake(fn ($request) => Http::response($this->answer($request, $notice, isset($request['oID'])
            ? ['StatCode' => '11', 'TranID' => '']
            : ['OrderID' => 'another-order'])));

        $this->fiuuPosts('cashier.notify', $notice, null)->assertServerError();
        $this->assertSame('77001', $transaction->refresh()->payload['claimed']);

        $this->travel(2)->days();
        $this->artisan('cashier:renew')->assertSuccessful();
        $this->assertTrue($transaction->refresh()->failed());
    }

    public function test_an_unconfirmed_claim_does_not_keep_an_order_open_for_ever(): void
    {
        Http::fake(['*' => Http::response(['error' => 'Too many requests'])]);
        $transaction = $this->createUser()->checkout(2900)->transaction();
        $this->fiuuPosts('cashier.notify', $this->notice($transaction), null)->assertServerError();

        $this->travel(29)->days();
        $this->artisan('cashier:renew');
        $this->assertTrue($transaction->refresh()->pending());

        $this->travel(2)->days();
        $this->artisan('cashier:renew');
        $this->assertTrue($transaction->refresh()->failed());
    }

    public function test_canceling_an_outdated_copy_keeps_the_period_just_paid_for(): void
    {
        $subscription = $this->paidSubscription();
        $renewal = $this->pendingRenewal($subscription);

        $outdated = Subscription::find($subscription->id);
        $this->notify($renewal)->assertOk();
        $outdated->cancel();

        $this->assertTrue($subscription->refresh()->valid());
        $this->assertTrue($subscription->next_billing_at->equalTo($subscription->ends_at));
    }

    public function test_refusals_for_a_period_paid_late_do_not_count_against_the_next(): void
    {
        $subscription = $this->paidSubscription();
        $first = $this->pendingRenewal($subscription);
        $this->notify($first, '11')->assertOk();

        $this->travel(1)->days();
        $this->notify($this->pendingRenewal($subscription, ['fiuu_id' => '77002']), '11')->assertOk();
        $this->travel(1)->days();
        $last = $this->pendingRenewal($subscription, ['fiuu_id' => '77003']);
        $this->notify($first)->assertOk();
        $this->notify($last, '11')->assertOk();

        $this->assertSame(0, $subscription->consecutiveFailures());
    }

    public function test_a_payment_without_a_creation_date_still_settles(): void
    {
        $transaction = $this->createUser()->checkout(2900)->transaction();
        DB::table('transactions')->update(['created_at' => null]);

        $this->notify($transaction, '00', ['extraP' => '{"token":"tok_1"}'])->assertOk();
        $this->assertTrue($transaction->refresh()->paid());
        $this->assertSame('tok_1', $transaction->owner->fiuu_token);
    }

    public function test_a_renewal_fiuu_says_was_paid_after_all_is_not_charged_again(): void
    {
        $subscription = $this->paidSubscription();
        $renewal = $this->pendingRenewal($subscription);
        $this->notify($renewal, '11')->assertOk();

        // Reported paid, but Fiuu does not answer when asked to confirm it.
        Http::fake(['*' => Http::response('', 503)]);
        $this->fiuuPosts('cashier.callback', $this->notice($renewal), null)->assertServerError();
        $this->assertSame('77001', $renewal->refresh()->payload['claimed']);

        Event::fake([PaymentUnresolved::class]);
        $this->travel(5)->days();
        $this->assertTrue($subscription->refresh()->dueForRenewal());
        $this->artisan('cashier:renew');

        $this->assertNull($subscription->renew());
        Http::assertNotSent(fn ($request) => ! str_contains($request->url(), 'q_by_'));

        // Held until somebody settles it, so somebody has to be told, once.
        $this->travel(31)->days();
        $this->artisan('cashier:renew')->assertFailed();
        $this->artisan('cashier:renew')->assertFailed();
        Event::assertDispatchedTimes(PaymentUnresolved::class, 1);
        $this->assertTrue($subscription->hasPendingPayment());

        // Fiuu's refusal arriving again does not settle it. The merchant does.
        $this->notify($renewal, '11')->assertOk();
        $this->assertTrue($subscription->hasPendingPayment());
        $renewal->settle(Transaction::STATUS_FAILED);
        $this->assertFalse($subscription->hasPendingPayment());
        $this->assertTrue($subscription->refresh()->dueForRenewal());
    }

    public function test_a_late_first_payment_or_one_the_customer_replaced_is_not_a_renewal(): void
    {
        Http::fake(['*' => Http::response([['status' => 'accepted', 'tranID' => 77001]])]);
        config()->set('cashier-fiuu.max_retries', 1);

        $started = $this->createUser(['fiuu_token' => 'tok_123'])->newSubscription('default', 'pro')->price(2900)->monthly()->add();
        $replaced = $this->paidSubscription([], $this->createUser(['email' => 'b@example.com', 'fiuu_token' => 'tok_9']));

        $late = [$started->transactions()->sole(), $this->pendingRenewal($replaced)];
        foreach ($late as $payment) {
            $this->notify($payment, '11')->assertOk();
        }

        $again = $replaced->owner->newSubscription('default', 'pro')->price(2900)->monthly()->checkout()->transaction();
        $this->notify($again, '00', ['tranID' => '88001'])->assertOk();

        foreach ([$started, $replaced] as $i => $subscription) {
            Event::fake([PaymentPaidLate::class]);
            $this->notify($late[$i])->assertOk();

            $this->assertRenewed(false);
            $this->assertFalse($subscription->refresh()->valid());
        }
    }
}

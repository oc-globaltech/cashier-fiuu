<?php

namespace OcGlobalTech\CashierFiuu\Tests;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use OcGlobalTech\CashierFiuu\Cashier;
use OcGlobalTech\CashierFiuu\Events\FailureReportedAfterPaid;
use OcGlobalTech\CashierFiuu\Events\PaymentFailed;
use OcGlobalTech\CashierFiuu\Events\PaymentPaidLate;
use OcGlobalTech\CashierFiuu\Events\PaymentSucceeded;
use OcGlobalTech\CashierFiuu\Events\PaymentUnresolved;
use OcGlobalTech\CashierFiuu\Events\SubscriptionRenewed;
use OcGlobalTech\CashierFiuu\Exceptions\FiuuRequestFailed;
use OcGlobalTech\CashierFiuu\Exceptions\IncompletePayment;
use OcGlobalTech\CashierFiuu\Exceptions\SubscriptionUpdateFailure;
use OcGlobalTech\CashierFiuu\Fiuu;
use OcGlobalTech\CashierFiuu\Subscription;
use OcGlobalTech\CashierFiuu\Transaction;

/**
 * Regressions for the 1.3.1 billing lifecycle and settlement fixes.
 */
class SettlementTest extends TestCase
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
    protected function paidSubscription(): Subscription
    {
        $subscription = $this->subscription();

        $subscription->transactions()->create([
            'user_id' => $subscription->user_id, 'order_id' => 'sub-'.Str::random(8), 'type' => Transaction::TYPE_CHECKOUT,
            'status' => Transaction::STATUS_PAID, 'amount' => 2900, 'currency' => 'MYR',
        ])->forceFill(['created_at' => now()->subMonth()])->save();

        return $subscription;
    }

    protected function notify(Transaction $transaction, string $status = '00', array $extra = [])
    {
        $payload = array_merge([
            'nbcb' => '1', 'tranID' => '77001', 'orderid' => $transaction->order_id, 'status' => $status,
            'domain' => 'ACME', 'amount' => app(Fiuu::class)->formatAmount($transaction->amount),
            'currency' => $transaction->currency, 'appcode' => 'A1', 'paydate' => '2026-01-01 12:00:00',
        ], $extra);

        $payload['skey'] = app(Fiuu::class)->notificationSkey($payload, $transaction->notificationKey());

        return $this->fiuuPosts('cashier.notify', $payload);
    }

    /** A requery answer for the transaction, signed as Fiuu signs it. */
    protected function requeryReply(Transaction $transaction, string $statCode): array
    {
        $amount = app(Fiuu::class)->formatAmount($transaction->amount);

        return [
            'StatCode' => $statCode, 'OrderID' => $transaction->order_id, 'Amount' => $amount,
            'Domain' => 'ACME', 'TranID' => '77001',
            'VrfKey' => md5($amount.'top-secret-key'.'ACME'.'77001'.$statCode),
        ];
    }

    public function test_order_ids_for_a_uuid_key_stay_unique_and_within_forty_characters(): void
    {
        $owner = (new User)->setKeyType('string')->setIncrementing(false);
        $owner->id = (string) Str::uuid();

        $first = Cashier::orderId($owner, 'sub');
        $second = Cashier::orderId($owner, 'sub');

        $this->assertNotSame($first, $second);
        $this->assertLessThanOrEqual(40, strlen($first));
    }

    public function test_a_removed_card_is_not_charged_by_the_renewal(): void
    {
        Http::fake();

        $subscription = $this->subscription();

        $subscription->owner->deletePaymentMethod();

        $this->artisan('cashier:renew')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertNull($subscription->refresh()->fiuu_token);
        $this->assertTrue($subscription->latestTransaction()->failed());
    }

    public function test_a_new_card_reaches_every_subscription(): void
    {
        $subscription = $this->subscription();
        $other = $this->subscription(['type' => 'addon'], $subscription->owner);

        $subscription->owner->updateDefaultPaymentMethodFromExtraP(['token' => 'tok_new']);

        $this->assertSame('tok_new', $subscription->refresh()->fiuu_token);
        $this->assertSame('tok_new', $other->refresh()->fiuu_token);
    }

    public function test_a_subscription_with_no_card_lapses_once_the_retries_run_out(): void
    {
        Http::fake();

        $user = $this->createUser();
        $subscription = $this->subscription([], $user);

        foreach (range(1, 4) as $run) {
            $this->artisan('cashier:renew')->assertSuccessful();
            $this->travel(2)->days();
        }

        Http::assertNothingSent();
        $this->assertTrue($subscription->refresh()->ended());
        $this->assertFalse($user->refresh()->subscribed());
    }

    public function test_an_unpaid_trial_cannot_be_canceled_and_resumed_into_access(): void
    {
        $user = $this->createUser();

        $subscription = $user->newSubscription('default', 'pro')->price(2900)->monthly()
            ->trialDays(14)->checkout()->transaction()->subscription;

        $this->assertFalse($subscription->valid(), 'An unpaid trial must not grant access.');

        $subscription->cancel();

        $this->assertFalse($subscription->valid());
        $this->expectException(\LogicException::class);

        $subscription->resume();
    }

    public function test_a_trial_canceled_outright_no_longer_grants_access(): void
    {
        $subscription = $this->subscription(['trial_ends_at' => now()->addWeek(), 'next_billing_at' => now()->addWeek()]);

        $this->assertTrue($subscription->valid());

        $subscription->cancelNow();

        $this->assertFalse($subscription->valid());
    }

    public function test_a_declined_payment_does_not_validate(): void
    {
        $transaction = $this->pendingRenewal($this->subscription(), ['status' => Transaction::STATUS_FAILED]);

        $this->expectException(IncompletePayment::class);

        $transaction->asPayment()->validate();
    }

    public function test_a_charge_is_refused_while_another_is_still_pending(): void
    {
        Http::fake();

        $subscription = $this->subscription();

        // Another renewal run took the lock after this one read the subscription.
        $this->pendingRenewal($subscription);

        try {
            $subscription->charge();
            $this->fail('A second pending charge was created.');
        } catch (SubscriptionUpdateFailure) {
        }

        Http::assertNothingSent();
        $this->assertSame(1, $subscription->transactions()->count());
    }

    public function test_a_renewal_settled_mid_run_is_not_charged_again(): void
    {
        $first = $this->subscription(['next_billing_at' => now()->subDays(2)]);
        $second = $this->subscription(['type' => 'addon']);
        $pending = $this->pendingRenewal($second);

        // Fiuu confirms the second subscription's charge while the run is
        // still busy charging the first.
        Http::fake(function () use ($pending) {
            if ($pending->refresh()->pending()) {
                $this->notify($pending)->assertOk();
            }

            return Http::response([['status' => 'accepted', 'tranID' => 1]]);
        });

        $this->artisan('cashier:renew')->assertSuccessful();

        $this->assertSame(1, $first->transactions()->count());
        $this->assertSame(1, $second->transactions()->count());
    }

    public function test_a_plan_change_that_loses_the_lock_keeps_the_old_plan(): void
    {
        Http::fake();

        $subscription = $this->subscription(['next_billing_at' => now()->addWeek()]);

        // A renewal takes the lock between swapAndInvoice's check and its charge.
        Subscription::saved(function (Subscription $saved) {
            if ($saved->plan === 'enterprise' && ! $saved->hasPendingPayment()) {
                $this->pendingRenewal($saved);
            }
        });

        try {
            $subscription->swapAndInvoice('enterprise', 9900);
            $this->fail('The plan change charged despite a pending renewal.');
        } catch (SubscriptionUpdateFailure) {
        }

        $this->assertSame('pro', $subscription->refresh()->plan);
        $this->assertSame(2900, $subscription->amount);
    }

    public function test_pending_refunds_do_not_crowd_charges_out_of_reconciliation(): void
    {
        $subscription = $this->subscription();

        $subscription->transactions()->create([
            'user_id' => $subscription->user_id, 'order_id' => 'rfd-1', 'type' => Transaction::TYPE_REFUND,
            'status' => Transaction::STATUS_PENDING, 'amount' => 1000, 'currency' => 'MYR',
        ])->forceFill(['created_at' => now()->subDays(3)])->save();

        $renewal = $this->pendingRenewal($subscription);

        Http::fake(['*' => Http::response($this->requeryReply($renewal, '00'))]);

        $this->travel(3)->hours();

        $this->artisan('cashier:renew', ['--limit' => 1])->assertSuccessful();

        $this->assertTrue($renewal->refresh()->paid());
    }

    public function test_an_abandoned_charge_fiuu_did_take_is_settled_not_written_off(): void
    {
        Event::fake([FailureReportedAfterPaid::class]);

        $renewal = $this->pendingRenewal($this->subscription());

        Http::fake(['*' => Http::response($this->requeryReply($renewal, '00'))]);

        $this->travel(2)->days();

        $this->artisan('cashier:renew')->assertSuccessful();

        $this->assertTrue($renewal->refresh()->paid());
        Event::assertNotDispatched(FailureReportedAfterPaid::class);
    }

    public function test_a_webhook_and_a_requery_for_one_payment_advance_the_period_once(): void
    {
        $subscription = $this->subscription(['next_billing_at' => now()->addHour()]);
        $renewal = $this->pendingRenewal($subscription);

        Event::fake([SubscriptionRenewed::class]);

        // The webhook lands while the renewal command is waiting on its requery.
        Http::fake(function () use ($renewal) {
            $this->notify($renewal)->assertOk();

            return Http::response($this->requeryReply($renewal, '00'));
        });

        $this->travel(3)->hours();

        $this->artisan('cashier:renew')->assertSuccessful();

        Event::assertDispatchedTimes(SubscriptionRenewed::class, 1);
        $this->assertTrue($subscription->refresh()->next_billing_at->lt(now()->addMonths(1)->addDay()));
    }

    public function test_a_settlement_that_breaks_half_way_is_reapplied_by_the_retry(): void
    {
        Http::fake();

        $subscription = $this->subscription();
        $renewal = $this->pendingRenewal($subscription);

        $failOnce = true;
        Event::listen(SubscriptionRenewed::class, function () use (&$failOnce) {
            if ($failOnce) {
                $failOnce = false;

                throw new \RuntimeException('listener failed');
            }
        });

        $this->notify($renewal)->assertStatus(500);
        $this->assertTrue($renewal->refresh()->pending());

        $this->notify($renewal)->assertOk();

        $this->assertTrue($renewal->refresh()->paid());
        $this->assertTrue($subscription->refresh()->next_billing_at->isFuture());

        $this->artisan('cashier:renew')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_a_stale_failure_notice_does_not_undo_a_paid_renewal(): void
    {
        Event::fake([FailureReportedAfterPaid::class]);

        $subscription = $this->subscription();
        $renewal = $this->pendingRenewal($subscription);

        $this->notify($renewal)->assertOk();
        $this->notify($renewal, '11')->assertOk();

        $this->assertTrue($renewal->refresh()->paid());
        $this->assertTrue($subscription->refresh()->active());
        $this->assertFalse($subscription->pastDue());

        Event::assertDispatchedTimes(FailureReportedAfterPaid::class, 1);
        Event::assertDispatched(FailureReportedAfterPaid::class, fn (FailureReportedAfterPaid $event) => $event->transaction->is($renewal)
            && $event->transaction->paid()
            && $event->payload['tranID'] === '77001'
            && $event->payload['status'] === '11');
    }

    public function test_a_requery_that_finds_a_paid_payment_failed_reports_it(): void
    {
        Event::fake([FailureReportedAfterPaid::class]);

        $renewal = $this->pendingRenewal($this->subscription(), ['status' => Transaction::STATUS_PAID]);
        $reply = $this->requeryReply($renewal, '11');

        Http::fake(['*' => Http::response($reply)]);

        $this->assertFalse($renewal->reconcile());

        $this->assertTrue($renewal->refresh()->paid());
        Event::assertDispatched(FailureReportedAfterPaid::class, fn (FailureReportedAfterPaid $event) => $event->payload === $reply);
    }

    public function test_an_ordinary_refusal_is_not_reported_as_a_failure_after_payment(): void
    {
        Event::fake([FailureReportedAfterPaid::class, PaymentFailed::class]);

        $renewal = $this->pendingRenewal($this->subscription());

        $this->notify($renewal, '11')->assertOk();
        $this->notify($renewal, '11')->assertOk();

        $this->assertTrue($renewal->refresh()->failed());
        Event::assertNotDispatched(FailureReportedAfterPaid::class);

        // Fiuu's retry of the refusal is not a second failed attempt.
        Event::assertDispatchedTimes(PaymentFailed::class, 1);
    }

    /**
     * A queued job can hold a row it loaded before the payment cleared.
     */
    public function test_a_failure_applied_through_a_stale_row_is_still_reported(): void
    {
        $renewal = $this->pendingRenewal($this->subscription());
        $stale = Transaction::find($renewal->id);

        $this->notify($renewal)->assertOk();

        Event::fake([FailureReportedAfterPaid::class]);
        $this->assertTrue($stale->pending());
        $this->assertFalse($stale->applyNotification(['status' => '11']));

        Event::assertDispatched(FailureReportedAfterPaid::class, fn (FailureReportedAfterPaid $event) => $event->transaction->paid());
    }

    public function test_only_a_failure_is_reported_for_a_paid_payment(): void
    {
        Event::fake([FailureReportedAfterPaid::class]);

        $renewal = $this->pendingRenewal($this->subscription(), ['status' => Transaction::STATUS_PAID]);

        $this->notify($renewal, '00')->assertOk();
        $this->notify($renewal, '22')->assertOk();

        Event::assertNotDispatched(FailureReportedAfterPaid::class);
    }

    public function test_a_failed_renewal_that_was_paid_after_all_pays_for_its_period(): void
    {
        Event::fake([PaymentPaidLate::class, PaymentSucceeded::class, SubscriptionRenewed::class]);
        Http::fake(['*' => Http::response([['status' => 'accepted', 'tranID' => 77002]])]);

        $subscription = $this->paidSubscription();
        $renewal = $this->pendingRenewal($subscription);

        $this->notify($renewal, '11')->assertOk();
        $this->assertTrue($subscription->refresh()->pastDue());

        $this->notify($renewal)->assertOk();
        $this->notify($renewal)->assertOk();

        $this->assertTrue($subscription->refresh()->active());
        $this->assertFalse($subscription->pastDue());

        // Not charged again for it.
        $this->travel(2)->days();
        $this->artisan('cashier:renew')->assertSuccessful();
        $this->assertFalse($subscription->hasPendingPayment());

        Event::assertDispatchedTimes(SubscriptionRenewed::class, 1);
        Event::assertDispatchedTimes(PaymentPaidLate::class, 1);
        Event::assertDispatched(PaymentPaidLate::class, fn (PaymentPaidLate $event) => $event->renewed);
        Event::assertNotDispatched(PaymentSucceeded::class);
    }

    /**
     * The customer may have canceled it, so it must not be charged again.
     */
    public function test_a_late_renewal_does_not_revive_a_subscription_that_ended(): void
    {
        config()->set('cashier-fiuu.max_retries', 1);

        $subscription = $this->paidSubscription();
        $renewal = $this->pendingRenewal($subscription);

        $renewal->settle(Transaction::STATUS_FAILED, [], [], 'Abandoned');
        $this->assertTrue($subscription->refresh()->ended());

        $this->notify($renewal, '00', ['extraP' => '{"token":"tok_late"}'])->assertOk();

        $this->assertTrue($subscription->refresh()->onGracePeriod());
        $this->assertSame('tok_123', $subscription->fiuu_token);

        $this->travel(40)->days();
        $this->artisan('cashier:renew')->assertSuccessful();
        $this->assertTrue($subscription->refresh()->ended());
        $this->assertFalse($subscription->hasPendingPayment());
    }

    /**
     * The retry already paid for the period, so this money is owed back.
     */
    public function test_a_late_renewal_after_a_paid_retry_moves_nothing(): void
    {
        $subscription = $this->paidSubscription();
        $first = $this->pendingRenewal($subscription);
        $this->notify($first, '11')->assertOk();

        $this->travel(1)->days();
        $retry = $this->pendingRenewal($subscription);
        $this->notify($retry, '00', ['tranID' => '77002'])->assertOk();
        $billing = $subscription->refresh()->next_billing_at;

        Event::fake([PaymentPaidLate::class]);
        $this->notify($first)->assertOk();

        $this->assertTrue($first->refresh()->paid());
        $this->assertTrue($billing->equalTo($subscription->refresh()->next_billing_at));
        Event::assertDispatched(PaymentPaidLate::class, fn (PaymentPaidLate $event) => ! $event->renewed);
    }

    /**
     * The retry cannot be called back, so two payments buy two periods.
     */
    public function test_a_late_renewal_while_its_retry_is_pending_loses_neither_payment(): void
    {
        $subscription = $this->paidSubscription();
        $first = $this->pendingRenewal($subscription);
        $this->notify($first, '11')->assertOk();

        $this->travel(1)->days();
        $retry = $this->pendingRenewal($subscription);

        $this->notify($first)->assertOk();
        $billing = $subscription->refresh()->next_billing_at;
        $this->assertTrue($billing->isFuture());

        $this->notify($retry, '00', ['tranID' => '77002'])->assertOk();
        $this->assertTrue($subscription->addInterval($billing)->equalTo($subscription->refresh()->next_billing_at));
    }

    public function test_a_plan_change_paid_late_is_not_a_renewal(): void
    {
        $subscription = $this->paidSubscription();
        $change = $this->pendingRenewal($subscription, ['payload' => ['swap_from' => ['plan' => 'pro', 'amount' => 2900]]]);
        $billing = $subscription->refresh()->next_billing_at;

        $this->notify($change, '11')->assertOk();
        $this->notify($change)->assertOk();

        $this->assertTrue($change->refresh()->paid());
        $this->assertTrue($billing->equalTo($subscription->refresh()->next_billing_at));
    }

    /**
     * Fiuu took this charge, so failing it unasked would bill the customer twice.
     */
    public function test_an_accepted_charge_is_not_written_off_while_fiuu_cannot_be_asked(): void
    {
        $subscription = $this->paidSubscription();
        $renewal = $this->pendingRenewal($subscription);
        $reply = ['StatCode' => 'unsigned'];

        Http::fake(['*' => function () use (&$reply) {
            return Http::response($reply);
        }]);

        $this->travel(2)->days();
        $this->artisan('cashier:renew')->assertFailed();

        $this->assertTrue($renewal->refresh()->pending());

        $reply = $this->requeryReply($renewal, '00');
        $this->artisan('cashier:renew')->assertSuccessful();

        $this->assertTrue($renewal->refresh()->paid());
        $this->assertTrue($subscription->refresh()->active());
        $this->assertSame(1, $subscription->transactions()->where('type', Transaction::TYPE_RECURRING)->count());
    }

    /**
     * The reply was lost, so there is no transaction ID, but Fiuu may have it.
     */
    public function test_a_charge_whose_reply_was_lost_is_not_written_off_or_charged_again(): void
    {
        $subscription = $this->paidSubscription();
        $sent = 0;
        $down = true;

        Http::fake(['*' => function ($request) use (&$sent, &$down, $subscription) {
            if (str_contains($request->url(), 'Recurring')) {
                $sent++;
            }

            if ($down) {
                throw new \Illuminate\Http\Client\ConnectionException('timed out');
            }

            $renewal = $subscription->transactions()->where('type', Transaction::TYPE_RECURRING)->sole();

            return Http::response(['OrderID' => $renewal->order_id, 'VrfKey' => md5(
                '29.00top-secret-keyACME'.$renewal->order_id.'00'
            )] + $this->requeryReply($renewal, '00'));
        }]);

        $this->artisan('cashier:renew')->assertSuccessful();
        $renewal = $subscription->transactions()->where('type', Transaction::TYPE_RECURRING)->sole();
        $this->assertNull($renewal->fiuu_id);

        $this->travel(2)->days();
        $this->artisan('cashier:renew')->assertFailed();

        $this->assertTrue($renewal->refresh()->pending());
        $this->assertSame(1, $sent);

        $down = false;
        $this->artisan('cashier:renew')->assertSuccessful();

        $this->assertTrue($renewal->refresh()->paid());
        $this->assertSame(1, $sent);
    }

    /**
     * A declined card leaves its transaction ID on the row; the second card
     * paid under another one.
     */
    public function test_a_failed_payment_is_requeried_by_the_attempt_that_paid(): void
    {
        $payment = $this->createUser()->checkout(2900)->transaction();
        $payment->markAsFailed(['tranID' => '88001'], 'Declined');

        Http::fake([
            '*/q_oid_batch.php' => Http::response([
                ['TranID' => '88001', 'StatCode' => '11'], ['TranID' => '88002', 'StatCode' => '00'],
            ]),
            '*/q_by_tid.php' => fn ($request) => Http::response(['TranID' => $request['txID'], 'VrfKey' => md5(
                '29.00top-secret-keyACME'.$request['txID'].'00'
            )] + $this->requeryReply($payment, '00')),
        ]);

        $this->assertTrue($payment->reconcile());
        $this->assertTrue($payment->refresh()->paid());
        $this->assertSame('88002', $payment->fiuu_id);
    }

    public function test_a_dead_second_checkout_does_not_hide_the_subscription_that_is_paying(): void
    {
        $paying = $this->paidSubscription();
        $this->travel(1)->minutes();
        $this->subscription(['fiuu_status' => Subscription::STATUS_INCOMPLETE], $paying->owner)->cancelNow();

        $this->assertTrue($paying->owner->fresh()->subscribed());
        $this->assertTrue($paying->owner->fresh()->subscription()->is($paying));
    }

    /**
     * The charge was already on its way, so the period it bought is delivered,
     * but the customer said stop and nothing may be charged after it.
     */
    public function test_a_cancellation_made_while_a_renewal_is_pending_stands(): void
    {
        foreach (['cancel', 'cancelNow', 'cancel before the first charge'] as $how) {
            $subscription = str_ends_with($how, 'charge') ? $this->subscription() : $this->paidSubscription();
            $renewal = $this->pendingRenewal($subscription);

            $subscription->{Str::before($how, ' ')}();
            $this->notify($renewal)->assertOk();
            $subscription->refresh();

            $this->assertTrue($renewal->refresh()->paid(), $how);
            $this->assertTrue($subscription->canceled(), $how);
            $this->assertTrue($subscription->onGracePeriod(), $how);
            $this->assertTrue($subscription->ends_at->equalTo($subscription->next_billing_at), $how);
        }

        Http::fake();
        $this->travel(40)->days();
        $this->artisan('cashier:renew')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_a_checkout_is_not_written_off_while_fiuu_is_down(): void
    {
        $payment = $this->createUser()->checkout(2900)->transaction();
        $status = 503;

        Http::fake(['*' => function () use (&$status) {
            return Http::response('', $status);
        }]);

        $this->travel(2)->days();
        $this->artisan('cashier:renew')->assertSuccessful();
        $this->assertTrue($payment->refresh()->pending());

        $status = 403;
        $this->artisan('cashier:renew')->assertSuccessful();
        $this->assertTrue($payment->refresh()->pending());

        $status = 429;
        $this->artisan('cashier:renew')->assertSuccessful();
        $this->assertTrue($payment->refresh()->pending());

        $status = 200;
        $this->artisan('cashier:renew')->assertSuccessful();
        $this->assertTrue($payment->refresh()->failed());
    }

    /**
     * The settlement rolled back, but Fiuu has said the money was taken.
     */
    public function test_a_paid_checkout_is_not_written_off_when_a_listener_throws(): void
    {
        $payment = $this->createUser()->checkout(2900)->transaction();

        Http::fake(['*' => Http::response(['VrfKey' => md5(
            '29.00top-secret-keyACME'.$payment->order_id.'00'
        )] + $this->requeryReply($payment, '00'))]);
        Event::listen(PaymentSucceeded::class, fn () => throw new \RuntimeException('broken listener'));

        $this->travel(2)->days();
        $this->artisan('cashier:renew')->assertSuccessful();

        $this->assertTrue($payment->refresh()->pending());
    }

    public function test_a_listener_that_throws_on_a_write_off_does_not_stop_renewals(): void
    {
        $due = $this->paidSubscription();
        $payment = $this->createUser(['email' => 'other@example.com'])->checkout(2900)->transaction();

        Event::listen(PaymentFailed::class, fn () => throw new \RuntimeException('broken listener'));
        Http::fake([
            '*Recurring*' => Http::response([['status' => 'accepted', 'tranID' => 1]]),
            '*' => Http::response(['StatCode' => 'unsigned']),
        ]);

        $this->travel(2)->days();
        $this->artisan('cashier:renew')->assertSuccessful();

        $this->assertTrue($payment->refresh()->pending());
        $this->assertTrue($due->hasPendingPayment());
    }

    /**
     * Fiuu never answers for the first one, which must not cost the second its turn.
     */
    public function test_a_payment_fiuu_never_answers_for_does_not_fill_the_batch(): void
    {
        $stuck = $this->pendingRenewal($this->subscription());
        $this->travel(1)->minutes();
        $other = $this->pendingRenewal(
            $this->subscription([], $this->createUser(['email' => 'other@example.com', 'fiuu_token' => 'tok_9'])),
            ['fiuu_id' => '77002']
        );

        Http::fake(fn ($request) => $request['txID'] === '77002'
            ? Http::response(['TranID' => '77002', 'VrfKey' => md5('29.00top-secret-keyACME7700200')] + $this->requeryReply($other, '00'))
            : Http::response('', 503));

        $this->travel(3)->hours();
        $this->artisan('cashier:renew', ['--limit' => 1])->assertSuccessful();
        $this->travel(1)->minutes();
        $this->artisan('cashier:renew', ['--limit' => 1])->assertSuccessful();

        $this->assertTrue($stuck->refresh()->pending());
        $this->assertTrue($other->refresh()->paid());
    }

    public function test_a_checkout_that_cannot_be_settled_does_not_block_the_write_off(): void
    {
        $stuck = $this->createUser()->checkout(2900)->transaction();
        $this->travel(1)->minutes();
        $abandoned = $this->createUser(['email' => 'other@example.com'])->checkout(2900)->transaction();

        Event::listen(PaymentSucceeded::class, fn () => throw new \RuntimeException('broken listener'));
        Http::fake(fn ($request) => $request['oID'] === $stuck->order_id
            ? Http::response(['VrfKey' => md5('29.00top-secret-keyACME'.$stuck->order_id.'00')] + $this->requeryReply($stuck, '00'))
            : Http::response([]));

        $this->travel(2)->days();

        foreach (range(1, 2) as $run) {
            $this->artisan('cashier:renew', ['--limit' => 1])->assertSuccessful();
            $this->travel(1)->hours();
        }

        $this->assertTrue($stuck->refresh()->pending());
        $this->assertTrue($abandoned->refresh()->failed());
    }

    public function test_a_subscription_awaiting_fiuu_does_not_use_up_the_limit(): void
    {
        $this->pendingRenewal($this->subscription(['next_billing_at' => now()->subDays(2)]));
        $waiting = $this->subscription([], $this->createUser(['email' => 'other@example.com', 'fiuu_token' => 'tok_9']));

        Http::fake(['*' => Http::response([['status' => 'accepted', 'tranID' => 1]])]);

        $this->artisan('cashier:renew', ['--limit' => 1])->assertSuccessful();

        $this->assertTrue($waiting->hasPendingPayment());
    }

    public function test_a_deleted_customers_card_is_not_charged(): void
    {
        config()->set('cashier-fiuu.max_retries', 1);
        Http::fake();

        $subscription = $this->paidSubscription();
        $subscription->owner->delete();

        $this->artisan('cashier:renew')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertTrue($subscription->refresh()->ended());
    }

    public function test_declined_plan_changes_do_not_use_up_the_renewal_retries(): void
    {
        $subscription = $this->paidSubscription();
        Http::fake(['*' => Http::response([['status' => 'failed', 'reason' => 'Do not honour']])]);

        $subscription->swapAndInvoice('enterprise', 9900);
        $subscription->swapAndInvoice('enterprise', 9900);
        $this->artisan('cashier:renew')->assertSuccessful();

        $this->assertSame(1, $subscription->consecutiveFailures());
        $this->assertTrue($subscription->refresh()->pastDue());
    }

    /**
     * It may not be given up nor sent again, so somebody has to be told.
     */
    public function test_a_charge_fiuu_never_answers_for_is_reported_once(): void
    {
        Event::fake([PaymentUnresolved::class]);
        Http::fake(['*' => Http::response('', 503)]);

        $renewal = $this->pendingRenewal($this->paidSubscription(), ['fiuu_id' => null]);

        $this->travel(3)->hours();
        $this->artisan('cashier:renew')->assertSuccessful();
        Event::assertNotDispatched(PaymentUnresolved::class);

        $this->travel(2)->days();
        $this->artisan('cashier:renew')->assertFailed();
        $this->artisan('cashier:renew')->assertFailed();

        $this->assertTrue($renewal->refresh()->pending());
        Event::assertDispatchedTimes(PaymentUnresolved::class, 1);

        $renewal->settle(Transaction::STATUS_PAID);
        $this->assertNull($renewal->refresh()->error_description);
        $this->artisan('cashier:renew')->assertSuccessful();
    }

    /**
     * A queued job runs again when it throws, under a new order ID.
     */
    public function test_a_one_off_charge_whose_reply_was_lost_is_not_sent_again(): void
    {
        $lost = [
            'timed out' => fn () => throw new \Illuminate\Http\Client\ConnectionException('timed out'),
            'gateway error' => fn () => Http::response('', 504),
            'not an answer' => fn () => Http::response(['error' => 'System is busy']),
        ];
        $reply = null;
        $sent = 0;

        Http::fake(['*' => function () use (&$reply, &$sent) {
            $sent++;

            return $reply();
        }]);

        foreach ($lost as $case => $reply) {
            $user = $this->createUser(['fiuu_token' => 'tok_123']);
            $sent = 0;

            try {
                $user->charge(5000);
                $this->fail("The lost reply went unnoticed: {$case}.");
            } catch (\Throwable $e) {
                $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e, $case);
            }

            $pending = $user->transactions()->sole();
            $this->assertTrue($pending->pending(), $case);

            try {
                $user->charge(5000);
                $this->fail("The charge was sent twice: {$case}.");
            } catch (FiuuRequestFailed $e) {
                $this->assertTrue($pending->is($e->transaction), $case);
            }

            $this->assertSame(1, $sent, $case);

            // Another customer, another amount and an order ID of the
            // application's own are not a retry. Neither is a settled charge.
            $reply = fn () => Http::response([['status' => 'accepted', 'tranID' => 77002]]);
            $this->createUser(['fiuu_token' => 'tok_9'])->charge(5000);
            $user->charge(6000);
            $user->charge(5000, ['order_id' => 'own-'.$sent.$user->id]);
            $pending->settle(Transaction::STATUS_FAILED);
            $user->charge(5000);
            // Accepted and awaiting its result: Fiuu answered that one.
            $user->charge(5000);

            $this->assertSame(6, $sent, $case);
        }
    }

    /**
     * A row stored by an earlier version can still hold one.
     */
    public function test_a_failed_reconciliation_does_not_stop_the_renewals(): void
    {
        if (! getenv('CASHIER_TEST_PGSQL_URL')) {
            $this->markTestSkipped('Only Postgres refuses to read a NUL in json.');
        }

        $subscription = $this->paidSubscription();
        $broken = $this->createUser()->checkout(5000)->transaction();
        \Illuminate\Support\Facades\DB::table('transactions')->where('id', $broken->id)->update([
            'status' => Transaction::STATUS_FAILED, 'payload' => '{"x":"a\u0000b"}', 'created_at' => now()->subDay(),
        ]);
        Http::fake(['*' => Http::response([['status' => 'accepted', 'tranID' => 77001]])]);

        $this->artisan('cashier:renew')->assertFailed();

        $this->assertTrue($subscription->hasPendingPayment());
    }

    public function test_a_charge_that_cannot_be_sent_is_not_recorded(): void
    {
        config()->set('cashier-fiuu.sandbox', true);
        Http::fake(['*' => Http::response([['status' => 'accepted', 'tranID' => 1]])]);

        $subscription = $this->paidSubscription();
        $this->artisan('cashier:renew')->assertSuccessful();

        foreach ([fn () => $subscription->swapAndInvoice('enterprise', 9900), fn () => $subscription->owner->charge(5000)] as $charge) {
            try {
                $charge();
                $this->fail('A charge was made without a host to send it to.');
            } catch (FiuuRequestFailed) {
            }
        }

        $this->assertSame('pro', $subscription->refresh()->plan);
        $this->assertSame(1, Transaction::count());

        config()->set('cashier-fiuu.sandbox_recurring_url', 'https://sandbox.example/Recurring');
        $this->artisan('cashier:renew')->assertSuccessful();
        $this->assertTrue($subscription->hasPendingPayment());
    }

    /**
     * A rotated key or a busy gateway says nothing about the customer's card.
     */
    public function test_a_request_fiuu_turns_away_does_not_end_the_subscription(): void
    {
        $subscription = $this->paidSubscription();
        $reason = 'Incorrect checksum';
        Http::fake(['*' => function () use (&$reason) {
            return Http::response([['status' => 'failed', 'reason' => $reason]]);
        }]);

        foreach (['Incorrect checksum', 'System is busy now', 'Merchant info not found', 'Incorrect checksum'] as $reason) {
            $this->artisan('cashier:renew')->assertSuccessful();
            $this->travel(25)->hours();
        }

        $this->assertTrue($subscription->refresh()->pastDue());

        foreach (range(1, 3) as $try) {
            $reason = 'Token not found';
            $this->artisan('cashier:renew')->assertSuccessful();
            $this->travel(25)->hours();
        }

        $this->assertTrue($subscription->refresh()->ended());
    }

    /**
     * 1.x let a quantity of zero through.
     */
    public function test_a_subscription_that_costs_nothing_lapses_and_blocks_nobody(): void
    {
        config()->set('cashier-fiuu.max_retries', 1);
        Http::fake(['*' => Http::response([['status' => 'accepted', 'tranID' => 1]])]);

        $free = $this->subscription(['quantity' => 0, 'next_billing_at' => now()->subDays(5)]);
        $due = $this->subscription([], $this->createUser(['email' => 'b@example.com', 'fiuu_token' => 'tok_9']));

        $this->artisan('cashier:renew', ['--limit' => 1])->expectsOutputToContain('Charged 0')->assertSuccessful();
        $this->artisan('cashier:renew', ['--limit' => 1])->assertSuccessful();

        $this->assertTrue($free->refresh()->ended());
        $this->assertTrue($due->hasPendingPayment());
    }

    public function test_a_customer_hidden_by_a_global_scope_is_still_charged(): void
    {
        Http::fake(['*' => Http::response([['status' => 'accepted', 'tranID' => 1]])]);
        $subscription = $this->paidSubscription();

        User::addGlobalScope('tenant', fn ($query) => $query->whereKey(0));

        try {
            $this->artisan('cashier:renew')->assertSuccessful();
        } finally {
            User::clearBootedModels();
            \Illuminate\Database\Eloquent\Model::setAllGlobalScopes([]);
        }

        $this->assertTrue($subscription->hasPendingPayment());
        Http::assertSent(fn ($request) => str_contains($request->data()[0], 'ali@example.com'));
    }

    public function test_a_renewal_refused_after_canceling_does_not_go_past_due(): void
    {
        $subscription = $this->paidSubscription();
        $renewal = $this->pendingRenewal($subscription);

        $subscription->cancelNow();
        $this->notify($renewal, '11')->assertOk();

        $this->assertTrue($subscription->refresh()->ended());
        $this->assertFalse($subscription->pastDue());
    }

    public function test_charging_a_subscription_that_ended_brings_it_back(): void
    {
        Http::fake(['*' => Http::response([['status' => 'accepted', 'tranID' => 77001]])]);

        $subscription = $this->paidSubscription()->cancelNow();
        $this->notify($subscription->charge())->assertOk();

        $this->assertTrue($subscription->refresh()->active());
        $this->assertNull($subscription->ends_at);
    }

    public function test_a_quantity_below_one_is_refused(): void
    {
        $subscription = $this->subscription();

        foreach ([
            fn () => $subscription->updateQuantity(0),
            fn () => $subscription->incrementQuantity(-1),
            fn () => $subscription->owner->newSubscription('default', 'pro')->quantity(0),
        ] as $change) {
            try {
                $change();
                $this->fail('A quantity below one was accepted.');
            } catch (\InvalidArgumentException) {
            }
        }

        $this->assertSame(1, $subscription->refresh()->quantity);
    }

    public function test_a_zero_interval_count_still_moves_the_billing_date_on(): void
    {
        $subscription = $this->subscription()->swap('pro', 2900, ['interval_count' => 0]);

        $this->assertTrue($subscription->addInterval(now())->isFuture());
    }

    public function test_an_accepted_charge_fiuu_says_failed_is_failed(): void
    {
        $renewal = $this->pendingRenewal($this->subscription(['next_billing_at' => now()->addMonth()]));

        Http::fake(['*' => Http::response($this->requeryReply($renewal, '11'))]);

        $this->travel(2)->days();
        $this->artisan('cashier:renew')->assertSuccessful();

        $this->assertTrue($renewal->refresh()->failed());
    }

    /**
     * cashier:renew holds rows it loaded before a webhook refused them.
     */
    public function test_a_payment_failed_by_another_process_is_still_late(): void
    {
        Event::fake([PaymentPaidLate::class, PaymentSucceeded::class]);

        $renewal = $this->pendingRenewal($this->subscription());
        $stale = Transaction::find($renewal->id);

        $this->notify($renewal, '11')->assertOk();

        $this->assertTrue($stale->pending());
        $this->assertTrue($stale->settle(Transaction::STATUS_PAID));

        Event::assertDispatched(PaymentPaidLate::class);
        Event::assertNotDispatched(PaymentSucceeded::class);
    }

    public function test_a_late_first_payment_does_not_start_the_subscription(): void
    {
        $transaction = $this->createUser()->newSubscription('default', 'pro')->price(2900)->monthly()
            ->checkout()->transaction();

        $this->notify($transaction, '11')->assertOk();
        $this->notify($transaction)->assertOk();

        $this->assertTrue($transaction->refresh()->paid());
        $this->assertFalse($transaction->subscription->refresh()->valid());
    }

    /**
     * Fiuu hands the card over once, so a listener that delivers after all needs it.
     */
    public function test_a_late_first_payment_can_be_delivered_with_its_card(): void
    {
        Event::listen(function (PaymentPaidLate $event) {
            $event->transaction->storeToken($event->card);
            $event->transaction->subscription->refresh()->recordFirstPayment($event->transaction);
        });

        $user = $this->createUser();
        $transaction = $user->newSubscription('default', 'pro')->price(2900)->monthly()->checkout()->transaction();

        $this->notify($transaction, '11')->assertOk();
        $this->notify($transaction, '00', ['extraP' => '{"token":"tok_second_card"}'])->assertOk();

        $this->assertTrue($transaction->subscription->refresh()->active());
        $this->assertSame('tok_second_card', $transaction->subscription->fiuu_token);
        $this->assertSame('tok_second_card', $user->refresh()->fiuu_token);
    }

    public function test_a_renewal_paid_during_the_grace_period_keeps_the_cancellation(): void
    {
        $subscription = $this->paidSubscription();
        $renewal = $this->pendingRenewal($subscription);

        $subscription->cancelAt(now()->addWeek());

        $this->notify($renewal)->assertOk();

        $this->assertTrue($subscription->refresh()->onGracePeriod());
    }

    public function test_swap_and_invoice_refuses_a_canceled_or_pending_subscription(): void
    {
        $canceled = $this->subscription(['fiuu_status' => Subscription::STATUS_CANCELED, 'ends_at' => now()->subDay()]);

        $pending = $this->subscription(['type' => 'addon']);
        $this->pendingRenewal($pending);

        foreach ([$canceled, $pending] as $subscription) {
            try {
                $subscription->swapAndInvoice('enterprise', 9900);
                $this->fail('swapAndInvoice charged a subscription it should have refused.');
            } catch (SubscriptionUpdateFailure) {
                $this->assertSame('pro', $subscription->refresh()->plan);
            }
        }
    }

    public function test_a_declined_plan_change_puts_the_old_plan_back(): void
    {
        $subscription = $this->subscription(['next_billing_at' => now()->addWeek()]);
        $billingAt = $subscription->next_billing_at;

        Http::fake(['*' => Http::response([['status' => 'accepted', 'tranID' => 77001]])]);

        $transaction = $subscription->swapAndInvoice('enterprise', 9900);

        $this->assertSame('enterprise', $subscription->refresh()->plan);

        // Fiuu declines it later, through the callback.
        $this->notify($transaction, '11')->assertOk();

        $subscription->refresh();

        $this->assertSame('pro', $subscription->plan);
        $this->assertSame(2900, $subscription->amount);
        $this->assertTrue($subscription->active());
        $this->assertEquals($billingAt, $subscription->next_billing_at);
    }

    public function test_a_notification_cannot_smuggle_in_a_plan_to_restore(): void
    {
        $subscription = $this->subscription();
        $renewal = $this->pendingRenewal($subscription);

        $this->notify($renewal, '11', ['swap_from' => ['plan' => 'enterprise', 'amount' => 101]])->assertOk();

        $this->assertSame('pro', $subscription->refresh()->plan);
        $this->assertTrue($subscription->pastDue());
    }
}

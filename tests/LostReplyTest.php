<?php

namespace OcGlobalTech\CashierFiuu\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use OcGlobalTech\CashierFiuu\Cashier;
use OcGlobalTech\CashierFiuu\Exceptions\FiuuRequestFailed;
use OcGlobalTech\CashierFiuu\Fiuu;
use OcGlobalTech\CashierFiuu\Subscription;
use OcGlobalTech\CashierFiuu\Transaction;

/**
 * Fiuu may have moved the money although nobody heard so.
 */
class LostReplyTest extends TestCase
{
    protected function unanswered(callable $action): Transaction
    {
        try {
            $action();
        } catch (FiuuRequestFailed $e) {
            $this->assertNotNull($e->transaction);

            return $e->transaction;
        }

        $this->fail('The lost reply went unnoticed.');
    }

    protected function paid(array $overrides = []): Transaction
    {
        return $this->createUser()->transactions()->create($overrides + [
            'order_id' => 'ord-1', 'fiuu_id' => '77001', 'type' => Transaction::TYPE_CHECKOUT,
            'status' => Transaction::STATUS_PAID, 'amount' => 5000, 'currency' => 'MYR',
        ]);
    }

    public function test_a_charge_fiuu_reported_paid_but_did_not_confirm_is_not_repeated(): void
    {
        Http::fake(['*' => fn () => throw new ConnectionException('timed out')]);
        $user = $this->createUser(['fiuu_token' => 'tok_1']);

        $charge = $this->unanswered(fn () => $user->charge(5000));

        $notice = ['nbcb' => '1', 'tranID' => '77001', 'orderid' => $charge->order_id, 'status' => '00', 'domain' => 'ACME',
            'amount' => '50.00', 'currency' => 'MYR', 'appcode' => 'A1', 'paydate' => '2026-01-01 12:00:00'];
        $notice['skey'] = app(Fiuu::class)->notificationSkey($notice, $charge->notificationKey());
        $this->fiuuPosts('cashier.callback', $notice, null)->assertServerError();
        $this->assertSame('77001', $charge->refresh()->payload['claimed']);

        $this->assertTrue($charge->is($this->unanswered(fn () => $user->charge(5000))));
        $this->assertSame(1, $user->transactions()->count());
    }

    public function test_adding_a_subscription_again_does_not_charge_again(): void
    {
        $sent = 0;
        $reply = fn () => throw new ConnectionException('timed out');
        Http::fake(['*' => function () use (&$reply, &$sent) {
            $sent++;

            return $reply();
        }]);
        $user = $this->createUser(['fiuu_token' => 'tok_1']);
        $add = fn () => $user->newSubscription('default', 'pro')->price(2900)->monthly()->add();

        try {
            $add();
        } catch (ConnectionException) {
        }

        $first = $this->unanswered($add);
        $this->assertSame(1, $user->subscriptions()->count());
        $this->assertSame(1, $sent);

        // Another subscription is no retry, and neither is one after a refusal.
        $reply = fn () => Http::response([['status' => 'accepted', 'tranID' => 77002]]);
        $user->newSubscription('storage', 'pro')->price(2900)->monthly()->add();
        $first->settle(Transaction::STATUS_FAILED);
        $add();
        $this->assertSame(3, $sent);
    }

    public function test_a_renewal_answered_without_a_status_is_not_sent_again(): void
    {
        $reply = ['error' => 'System error'];
        Http::fake(['*' => function () use (&$reply) {
            return Http::response($reply);
        }]);

        $subscription = $this->createUser(['fiuu_token' => 'tok_1'])->subscriptions()->create([
            'type' => 'default', 'plan' => 'pro', 'fiuu_status' => 'active', 'fiuu_token' => 'tok_1', 'amount' => 2900,
            'currency' => 'MYR', 'interval' => 'month', 'next_billing_at' => now()->subDay(),
        ]);

        $renewal = $this->unanswered(fn () => $subscription->renew());
        $this->assertTrue($renewal->pending());
        $this->assertNull($subscription->renew());
        Http::assertSentCount(1);

        // One refusal for the whole request is an answer.
        $renewal->settle(Transaction::STATUS_FAILED);
        $reply = ['status' => 'failed', 'reason' => 'Empty POST value'];
        $this->travel(30)->days();
        $this->assertTrue($subscription->refresh()->renew()->failed());
    }

    public function test_two_charges_at_once_take_turns_on_the_customer(): void
    {
        if (! getenv('CASHIER_TEST_PGSQL_URL')) {
            $this->markTestSkipped('Needs row locks, so Postgres.');
        }

        Http::fake(['*' => Http::response([['status' => 'accepted', 'tranID' => 77001]])]);
        $user = $this->createUser(['fiuu_token' => 'tok_1']);

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $user->charge(5000);

        $this->assertMatchesRegularExpression('/from "users".* for update$/', $queries[0]);
    }

    public function test_a_payment_confirmed_while_it_is_voided_is_recorded_as_given_back(): void
    {
        $payment = $this->paid(['status' => Transaction::STATUS_PENDING]);
        Http::fake(function () use ($payment) {
            Transaction::whereKey($payment->id)->update(['status' => Transaction::STATUS_PAID]);

            return Http::response(['StatCode' => '00']);
        });

        $payment->void();

        $this->assertTrue($payment->refunds()->sole()->paid());
        $this->assertSame(0, $payment->refresh()->refundable());
    }

    /**
     * 22 is a duplicate: the payment was reversed before, perhaps in the portal.
     */
    public function test_a_payment_reversed_elsewhere_has_nothing_left_to_refund(): void
    {
        Http::fake(['*' => Http::response(['StatCode' => '22'])]);
        $payment = $this->paid();

        $payment->void();

        $this->assertTrue($payment->refunds()->sole()->paid());
        $this->assertSame(0, $payment->refresh()->refundable());
    }

    public function test_a_refund_given_up_while_it_was_sent_again_keeps_its_money_reserved(): void
    {
        $payment = $this->paid();
        Http::fake(function ($request) use ($payment) {
            $payment->refunds()->update(['status' => Transaction::STATUS_FAILED]);
            $answer = ['RefundType' => $request['RefundType'], 'MerchantID' => 'ACME', 'RefID' => $request['RefID'],
                'RefundID' => '9001', 'TxnID' => '77001', 'Amount' => $request['Amount'], 'Status' => '22'];

            return Http::response($answer + ['Signature' => md5(implode('', $answer).'top-secret-key')]);
        });

        $payment->refund(2000);

        $this->assertTrue($payment->refunds()->sole()->pending());
        $this->assertSame(3000, $payment->refresh()->refundable());
    }

    public function test_the_sender_of_a_refusal_cannot_use_the_words_of_the_package(): void
    {
        foreach ([Transaction::VOIDED, 'Fiuu took MYR 1.00'] as $i => $words) {
            $payment = $this->paid(['order_id' => "ord-{$i}", 'status' => Transaction::STATUS_PENDING]);
            $payment->settle(Transaction::STATUS_FAILED, ['tranID' => '77001', 'error_desc' => $words]);

            $this->assertSame('Fiuu: '.$words, $payment->error_description);
            $this->assertTrue($payment->settle(Transaction::STATUS_PAID, ['tranID' => '77001', 'amount' => '50.00', 'currency' => 'MYR']));
        }
    }

    /**
     * Fiuu documents 32 characters for the order ID it sends back.
     */
    public function test_order_ids_come_back_whole_for_customers_with_a_uuid(): void
    {
        $user = $this->createUser();
        $user->setKeyType('string')->id = (string) Str::uuid();

        $ids = array_map(fn () => Cashier::orderId($user, 'chg'), range(1, 50));

        $this->assertCount(50, array_unique($ids));
        $this->assertSame(32, max(array_map('strlen', $ids)));
    }

    /**
     * A cash slip or a bank approval can take days.
     */
    public function test_an_order_fiuu_still_waits_for_is_not_written_off(): void
    {
        $order = $this->createUser()->newSubscription('default', 'pro')->price(2900)->monthly()->checkout()->transaction();
        $code = '22';
        Http::fake(function ($request) use (&$code, $order) {
            $answer = ['StatCode' => $code, 'TranID' => '77001', 'Amount' => '29.00', 'Domain' => 'ACME', 'OrderID' => $order->order_id, 'Currency' => 'MYR'];

            return Http::response($answer + ['VrfKey' => md5('29.00top-secret-keyACME'.$order->order_id.$code)]);
        });

        foreach ([2, 20] as $days) {
            $this->travel($days)->days();
            $this->artisan('cashier:renew')->assertSuccessful();
            $this->assertTrue($order->refresh()->pending());
        }

        // Asked by order ID, as the customer may have paid another way.
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'q_by_tid'));

        $code = '00';
        $this->artisan('cashier:renew')->assertSuccessful();
        $this->assertTrue($order->refresh()->paid());
        $this->assertTrue($order->subscription->active());
    }

    public function test_an_order_fiuu_waits_for_is_given_up_after_thirty_days(): void
    {
        $order = $this->createUser()->checkout(2900)->transaction();
        $order->forceFill(['payload' => ['awaiting' => '77001']])->save();
        Http::fake(['*' => Http::response(['error' => 'nothing'])]);

        $this->travel(31)->days();
        $this->artisan('cashier:renew')->assertSuccessful();

        $this->assertTrue($order->refresh()->failed());
    }
}

<?php

namespace OcGlobalTech\CashierFiuu\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use OcGlobalTech\CashierFiuu\Exceptions\FiuuRequestFailed;
use OcGlobalTech\CashierFiuu\Transaction;

class RefundTest extends TestCase
{
    const MERCHANT = 'ACME';

    const VERIFY = 'f5bb0c8de146c67b44babbf4e6584cc0';

    const SECRET = 'top-secret-key';

    public function test_a_refund_request_carries_the_documented_signature(): void
    {
        $this->fakeRefunds('pending');

        $transaction = $this->paidTransaction();

        $refund = $transaction->refunds()->first();

        $this->assertNull($refund);

        $transaction->refund(2000);

        $refund = $transaction->refunds()->first();

        Http::assertSent(function (Request $request) use ($refund) {
            return str_contains($request->url(), '/RMS/API/refundAPI/index.php')
                && $request['TxnID'] === '77001'
                && $request['Amount'] === '20.00'
                // Spec: md5( {RefundType}{MerchantID}{RefID}{TxnID}{Amount}{secret_key} )
                && $request['Signature'] === md5('P'.self::MERCHANT.$refund->order_id.'77001'.'20.00'.self::SECRET);
        });

        // Accepted, not settled: the money is reserved but still pending.
        $this->assertTrue($refund->pending());
        $this->assertSame('9001', $refund->fiuu_id);
        $this->assertSame(2000, $transaction->refresh()->refunded_amount);
    }

    /**
     * Fiuu may be paying it. Calling it refused would free the money, and the
     * next refund would pay the customer a second time.
     */
    public function test_a_refund_whose_answer_is_unclear_keeps_its_money_reserved(): void
    {
        $answers = [
            'bad signature' => ['Status' => '22', 'RefundID' => '9001', 'Signature' => str_repeat('0', 32)],
            'nothing recognisable' => [],
        ];
        $reply = [];
        $references = [];

        Http::fake(['*' => function (Request $request) use (&$reply, &$references) {
            if (str_contains($request->url(), 'q_by_refID')) {
                return Http::response(['RefundID' => '9001', 'Status' => 'success']);
            }

            $references[] = $request['RefID'];

            return Http::response($reply);
        }]);

        foreach ($answers as $case => $reply) {
            $payment = $this->paidTransaction('ord-'.$case);
            $references = [];

            $payment->refund(2000);
            $payment->refund(2000);

            $refund = $payment->refunds()->sole();
            $this->assertTrue($refund->pending(), $case);
            $this->assertSame([$refund->order_id, $refund->order_id], $references, $case);
            $this->assertSame(3000, $payment->refresh()->refundable(), $case);

            $refund->refundStatus();

            $this->assertTrue($refund->refresh()->paid(), $case);
            $this->assertSame(2000, $payment->refresh()->refunded_amount, $case);
        }
    }

    public function test_a_refund_fiuu_answers_as_failed_gives_the_money_back_to_the_balance(): void
    {
        Http::fake(['*' => fn (Request $request) => Http::response($this->acceptance($request, '11'))]);

        $payment = $this->paidTransaction();
        $payment->refund(2000);

        $this->assertTrue($payment->refunds()->sole()->failed());
        $this->assertSame(5000, $payment->refresh()->refundable());
    }

    public function test_a_refund_fiuu_refuses_is_never_counted(): void
    {
        Http::fake(['*' => Http::response(['error_code' => 'PR019', 'error_desc' => 'Refund is not allowed'])]);

        $transaction = $this->paidTransaction();

        $transaction->refund(2000);

        $this->assertTrue($transaction->refunds()->first()->failed());
        $this->assertSame(0, $transaction->refresh()->refunded_amount);
        $this->assertSame(5000, $transaction->refundable());
    }

    /**
     * Fiuu can accept a refund and reject it days later; the amount has to
     * stop counting when it does.
     */
    public function test_a_rejected_refund_is_given_back_to_the_refundable_balance(): void
    {
        $this->fakeRefunds('rejected');

        $transaction = $this->paidTransaction();
        $transaction->refund(2000);

        $this->assertSame(3000, $transaction->refresh()->refundable());

        $refund = $transaction->refunds()->first();

        $refund->refundStatus();

        Http::assertSent(function (Request $request) use ($refund) {
            return str_contains($request->url(), '/RMS/API/refundAPI/q_by_refID.php')
                // Spec: Signature = md5( {RefID}{MerchantID}{verify_key} )
                && $request['Signature'] === md5($refund->order_id.self::MERCHANT.self::VERIFY);
        });

        $this->assertTrue($refund->refresh()->failed());
        $this->assertSame(0, $transaction->refresh()->refunded_amount);
        $this->assertSame(5000, $transaction->refundable());
    }

    public function test_a_successful_refund_stays_counted(): void
    {
        $this->fakeRefunds('success');

        $transaction = $this->paidTransaction();
        $transaction->refund(2000);

        $refund = $transaction->refunds()->first();

        $refund->refundStatus();

        $this->assertTrue($refund->refresh()->paid());
        $this->assertSame(2000, $transaction->refresh()->refunded_amount);
    }

    /**
     * Refunds never call back, so the renewal command has to chase them.
     */
    public function test_the_renewal_command_settles_pending_refunds(): void
    {
        $this->fakeRefunds('success');

        $transaction = $this->paidTransaction();
        $transaction->refund(2000);

        $refund = $transaction->refunds()->first();

        $this->travel(3)->hours();

        $this->artisan('cashier:renew')->assertSuccessful();

        $this->assertTrue($refund->refresh()->paid());
    }

    /**
     * Fiuu accepts the refund request, then settles it later with $outcome.
     */
    public function test_voiding_a_payment_records_a_reversal_and_leaves_it_paid(): void
    {
        Http::fake(['*' => Http::response(['StatCode' => '00', 'TranID' => '77001'])]);

        $transaction = $this->paidTransaction();
        $stale = Transaction::find($transaction->id);

        $transaction->void();

        try {
            $stale->void();
            $this->fail('A voided payment was voided again.');
        } catch (FiuuRequestFailed) {
        }

        Http::assertSentCount(1);
        $reversal = $transaction->refunds()->sole();

        $this->assertTrue($transaction->refresh()->paid());
        $this->assertTrue($reversal->paid());
        $this->assertSame(Transaction::TYPE_REFUND, $reversal->type);
        $this->assertSame($transaction->amount, $reversal->amount);
        $this->assertSame(0, $transaction->refundable());
    }

    /**
     * A reversal names no amount, so after a refund it could give back more
     * than was paid.
     */
    public function test_a_payment_that_was_refunded_is_not_voided(): void
    {
        Http::fake(['*' => Http::response(['StatCode' => '00'])]);

        foreach ([
            'pending' => [1000, Transaction::STATUS_PENDING],
            'in part' => [2000, Transaction::STATUS_PAID],
            'in full' => [5000, Transaction::STATUS_PAID],
        ] as $case => [$amount, $status]) {
            $payment = $this->paidTransaction('ord-'.$case);
            $this->refundRow($payment, $amount, $status);

            try {
                $payment->void();
                $this->fail("The void was not refused: {$case}.");
            } catch (FiuuRequestFailed $e) {
                $this->assertStringContainsString('refund', $e->getMessage());
            }

            $this->assertSame(1, $payment->refunds()->count(), $case);
        }

        Http::assertNothingSent();
    }

    public function test_a_payment_whose_refund_was_refused_can_still_be_voided(): void
    {
        Http::fake(['*' => Http::response(['StatCode' => '00'])]);

        $payment = $this->paidTransaction();
        $payment->forceFill(['subscription_id' => 7, 'currency' => 'SGD'])->save();
        $this->refundRow($payment, 1000, Transaction::STATUS_FAILED);

        $payment->void();

        $reversal = $payment->refunds()->latest('id')->first();

        $this->assertSame(5000, $reversal->amount);
        $this->assertSame('SGD', $reversal->currency);
        $this->assertEquals(7, $reversal->subscription_id);
    }

    /**
     * No code is no answer: Fiuu may have voided it.
     */
    public function test_a_void_answered_without_a_code_keeps_its_money_reserved(): void
    {
        Http::fake(['*' => Http::response([])]);

        $payment = $this->paidTransaction();
        $payment->void();

        $this->assertTrue($payment->refunds()->sole()->pending());
        $this->assertSame(0, $payment->refresh()->refundable());
    }

    /**
     * The void takes the whole balance before Fiuu is asked about it.
     */
    public function test_a_refund_cannot_start_during_a_void(): void
    {
        $payment = $this->paidTransaction();

        Http::fake(['*' => function () use ($payment) {
            try {
                Transaction::find($payment->id)->refund(1000);
                $this->fail('The same money was given back twice.');
            } catch (FiuuRequestFailed) {
            }

            return Http::response(['StatCode' => '00']);
        }]);

        $payment->void();

        $this->assertSame(5000, $payment->refunds()->sole()->amount);
        $this->assertSame(5000, $payment->refresh()->refunded_amount);
    }

    /**
     * Fiuu may have voided it, so nothing else may give that money back until
     * asking again settles it.
     */
    public function test_a_void_whose_reply_was_lost_is_settled_by_asking_again(): void
    {
        $payment = $this->paidTransaction();
        $reply = Http::response('', 504);
        Http::fake(['*' => function () use (&$reply) {
            return $reply;
        }]);

        foreach ([fn () => $payment->void(), fn () => $payment->refund(1000)] as $attempt) {
            try {
                $attempt();
                $this->fail('An unanswered void went unnoticed.');
            } catch (FiuuRequestFailed) {
            }
        }

        $reply = Http::response([]);
        $this->travel(3)->hours();
        $this->artisan('cashier:renew')->assertSuccessful();
        $this->assertTrue($payment->refunds()->sole()->pending());

        // "Duplicate request is not allowed": the first one went through.
        $reply = Http::response(['StatCode' => '22']);
        $payment->void();

        $this->assertTrue($payment->refunds()->sole()->paid());
        $this->assertSame(0, $payment->refresh()->refundable());
    }

    /**
     * Money given back is not money taken, so dunning keeps its count.
     */
    public function test_a_void_does_not_restart_the_dunning_count(): void
    {
        Http::fake(['*' => Http::response(['StatCode' => '00'])]);

        $payment = $this->paidTransaction();

        $subscription = $payment->owner->subscriptions()->create([
            'type' => 'default', 'plan' => 'pro', 'fiuu_status' => 'past_due',
            'amount' => 5000, 'currency' => 'MYR', 'interval' => 'month',
        ]);

        $payment->forceFill(['subscription_id' => $subscription->id, 'created_at' => now()->subMinutes(2)])->save();

        $payment->replicate()->forceFill([
            'order_id' => 'ord-2', 'type' => Transaction::TYPE_RECURRING,
            'status' => Transaction::STATUS_FAILED, 'created_at' => now()->subMinute(),
        ])->save();

        $this->assertSame(1, $subscription->consecutiveFailures());

        $payment->void();

        $this->assertSame(1, $subscription->consecutiveFailures());
    }

    public function test_a_refused_void_records_nothing(): void
    {
        Http::fake(['*' => Http::response(['StatCode' => '11'])]);

        $transaction = $this->paidTransaction();

        $transaction->void();

        $this->assertTrue($transaction->refresh()->paid());
        $this->assertSame(0, $transaction->refunds()->count());
    }

    public function test_voiding_a_payment_that_never_cleared_marks_it_failed(): void
    {
        Http::fake(['*' => Http::response(['StatCode' => '00'])]);

        $transaction = $this->paidTransaction();
        $transaction->forceFill(['status' => Transaction::STATUS_PENDING])->save();

        $transaction->void();

        $this->assertTrue($transaction->refresh()->failed());
        $this->assertSame(0, $transaction->refunds()->count());
    }

    protected function refundRow(Transaction $payment, int $amount, string $status): Transaction
    {
        return $payment->refunds()->create([
            'user_id' => $payment->user_id, 'order_id' => 'rfd-'.$payment->order_id, 'type' => Transaction::TYPE_REFUND,
            'status' => $status, 'amount' => $amount, 'currency' => $payment->currency,
        ]);
    }

    protected function fakeRefunds(string $outcome): void
    {
        Http::fake([
            '*/refundAPI/index.php' => fn (Request $request) => Http::response($this->acceptance($request)),
            '*/refundAPI/q_by_refID.php' => Http::response(['RefundID' => '9001', 'Status' => $outcome]),
        ]);
    }

    /**
     * Fiuu's signed acknowledgement that it has taken the refund request.
     *
     * @return array<string, mixed>
     */
    protected function acceptance(Request $request, string $status = '22'): array
    {
        $result = [
            'RefundType' => 'P',
            'MerchantID' => self::MERCHANT,
            'RefID' => $request['RefID'],
            'RefundID' => '9001',
            'TxnID' => $request['TxnID'],
            'Amount' => $request['Amount'],
            'Status' => $status,
        ];

        // Spec: md5( {RefundType}{MerchantID}{RefID}{RefundID}{TxnID}{Amount}{Status}{secret_key} )
        $result['Signature'] = md5('P'.self::MERCHANT.$result['RefID'].'9001'.
            $result['TxnID'].$result['Amount'].$status.self::SECRET);

        return $result;
    }

    protected function paidTransaction(string $orderId = 'ord-1'): Transaction
    {
        $user = $this->createUser();

        return $user->transactions()->create([
            'order_id' => $orderId,
            'fiuu_id' => '77001',
            'type' => Transaction::TYPE_CHECKOUT,
            'status' => Transaction::STATUS_PAID,
            'amount' => 5000,
            'currency' => 'MYR',
        ]);
    }
}

<?php

namespace OcGlobalTech\CashierFiuu\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use OcGlobalTech\CashierFiuu\Events\DuplicatePaymentReported;
use OcGlobalTech\CashierFiuu\Events\FailureReportedAfterPaid;
use OcGlobalTech\CashierFiuu\Events\PaymentMismatched;
use OcGlobalTech\CashierFiuu\Events\PaymentPaidLate;
use OcGlobalTech\CashierFiuu\Events\PaymentSucceeded;
use OcGlobalTech\CashierFiuu\Exceptions\FiuuRequestFailed;
use OcGlobalTech\CashierFiuu\Fiuu;
use OcGlobalTech\CashierFiuu\Transaction;

/**
 * What was asked for, what Fiuu took, and what went back have to agree.
 */
class MoneyTest extends TestCase
{
    protected function notify(Transaction $transaction, array $fields = [], string $key = 'secret')
    {
        $payload = array_merge([
            'nbcb' => '1', 'tranID' => '77001', 'orderid' => $transaction->order_id, 'status' => '00',
            'domain' => 'ACME', 'amount' => app(Fiuu::class)->formatAmount($transaction->amount),
            'currency' => 'MYR', 'appcode' => 'A1', 'paydate' => '2026-01-01 12:00:00',
        ], $fields);

        $payload['skey'] = app(Fiuu::class)->notificationSkey($payload, $key);

        return $this->post(route('cashier.callback'), $payload);
    }

    protected function requeryReply(Transaction $transaction, array $fields = []): array
    {
        $reply = array_merge([
            'StatCode' => '00', 'OrderID' => $transaction->order_id, 'Domain' => 'ACME', 'TranID' => '77001',
            'Amount' => app(Fiuu::class)->formatAmount($transaction->amount), 'Currency' => 'MYR',
        ], $fields);

        return $reply + ['VrfKey' => md5(
            $reply['Amount'].'top-secret-key'.$reply['Domain'].$reply['OrderID'].$reply['StatCode']
        )];
    }

    protected function paid(int $amount = 5000): Transaction
    {
        $payment = $this->createUser()->checkout($amount)->transaction();
        $this->notify($payment)->assertOk();

        return $payment->refresh();
    }

    /** Fiuu's signed acceptance of whatever refund it was sent. */
    protected function accepted(Request $request): array
    {
        return [
            'RefundType' => 'P', 'RefID' => $request['RefID'], 'RefundID' => '9001', 'TxnID' => $request['TxnID'],
            'Amount' => $request['Amount'], 'Status' => '22',
            'Signature' => md5('PACME'.$request['RefID'].'9001'.$request['TxnID'].$request['Amount'].'22top-secret-key'),
        ];
    }

    public function test_a_payment_of_the_wrong_amount_or_currency_delivers_nothing(): void
    {
        Event::fake([PaymentMismatched::class, PaymentSucceeded::class, PaymentPaidLate::class]);

        foreach ([['amount' => '1.01'], ['currency' => 'IDR']] as $i => $wrong) {
            $user = $this->createUser(['email' => "{$i}@example.com"]);
            $payment = $user->newSubscription('default', 'pro')->price(2900)->monthly()->checkout()->transaction();

            $this->notify($payment, $wrong)->assertOk();
            $this->notify($payment, $wrong)->assertOk();

            $this->assertTrue($payment->refresh()->failed());
            $this->assertSame('77001', $payment->fiuu_id);
            $this->assertFalse($user->fresh()->subscribed());
            Event::assertDispatchedTimes(PaymentMismatched::class, $i + 1);
        }

        Event::assertNotDispatched(PaymentSucceeded::class);
        Event::assertNotDispatched(PaymentPaidLate::class);
    }

    public function test_a_wrong_amount_after_a_decline_is_not_a_late_payment(): void
    {
        Event::fake([PaymentMismatched::class, PaymentPaidLate::class]);

        $payment = $this->createUser()->checkout(5000)->transaction();
        $this->notify($payment, ['status' => '11'])->assertOk();
        $this->notify($payment, ['amount' => '1.01', 'tranID' => '77002'])->assertOk();

        $this->assertTrue($payment->refresh()->failed());
        Event::assertDispatchedTimes(PaymentMismatched::class, 1);
        Event::assertNotDispatched(PaymentPaidLate::class);
    }

    /**
     * Nobody could edit this one, so Fiuu did take money: failing the renewal
     * would charge the customer again the next day.
     */
    public function test_a_renewal_of_the_wrong_amount_is_held_not_charged_again(): void
    {
        Event::fake([PaymentMismatched::class]);
        Http::fake(['*Recurring*' => Http::response([['status' => 'accepted', 'tranID' => 77001]]), '*' => Http::response('', 503)]);

        $user = $this->createUser(['fiuu_token' => 'tok_1']);
        $subscription = $user->newSubscription('default', 'pro')->price(2900)->monthly()->add();
        $renewal = $subscription->latestTransaction();

        $this->notify($renewal, ['amount' => '30.00'], 'verify')->assertOk();
        $this->notify($renewal, ['amount' => '30.00'], 'verify')->assertOk();
        $this->travel(2)->days();
        $this->artisan('cashier:renew')->assertSuccessful();

        $this->assertTrue($renewal->refresh()->pending());
        $this->assertCount(1, Http::recorded(fn (Request $request) => str_contains($request->url(), 'Recurring')));
        Event::assertDispatchedTimes(PaymentMismatched::class, 1);

        $renewal->settle('paid');
        $this->assertTrue($user->fresh()->subscribed());
    }

    public function test_the_same_money_written_another_way_is_accepted(): void
    {
        foreach ([['amount' => '1,234.50'], ['amount' => '1234.5', 'currency' => 'RM'], ['currency' => '']] as $i => $written) {
            $payment = $this->createUser(['email' => "{$i}@example.com"])->checkout(123450)->transaction();
            $this->notify($payment, $written)->assertOk();

            $this->assertTrue($payment->refresh()->paid());
        }

        $payment = $this->createUser(['email' => 'rm@example.com'])->checkout(5000, ['currency' => 'RM'])->transaction();
        $this->notify($payment)->assertOk();
        $this->assertTrue($payment->refresh()->paid());
    }

    public function test_a_requery_must_be_about_this_order_and_this_amount(): void
    {
        Event::fake([PaymentMismatched::class]);

        $payment = $this->createUser()->checkout(5000)->transaction();
        $reply = $this->requeryReply($payment, ['OrderID' => 'someone-elses']);
        Http::fake(['*' => function () use (&$reply) {
            return Http::response($reply);
        }]);

        try {
            $payment->reconcile();
            $this->fail('An answer about another order was accepted.');
        } catch (FiuuRequestFailed) {
            $this->assertTrue($payment->refresh()->pending());
        }

        $reply = $this->requeryReply($payment, ['Amount' => '1.01']);
        $payment->reconcile();

        $this->assertTrue($payment->refresh()->failed());
        Event::assertDispatchedTimes(PaymentMismatched::class, 1);
    }

    public function test_a_second_payment_on_a_paid_order_is_reported(): void
    {
        Event::fake([DuplicatePaymentReported::class]);

        $payment = $this->paid();
        $this->notify($payment)->assertOk();
        Event::assertNotDispatched(DuplicatePaymentReported::class);

        $this->notify($payment, ['tranID' => '77002'])->assertOk();

        $this->assertSame('77001', $payment->refresh()->fiuu_id);
        Event::assertDispatched(DuplicatePaymentReported::class, fn ($event) => $event->payload['tranID'] === '77002');
    }

    /**
     * Fiuu never answered, so it may have taken the refund: asking again has to
     * use the same reference, which Fiuu refuses to pay twice.
     */
    public function test_a_refund_whose_reply_was_lost_is_sent_again_not_twice(): void
    {
        $payment = $this->paid();
        $sent = [];
        $reply = fn () => Http::response('', 504);

        Http::fake(['*' => function (Request $request) use (&$sent, &$reply) {
            $sent[] = $request['RefID'];

            return $reply($request);
        }]);

        try {
            $payment->refund();
            $this->fail('The timeout went unnoticed.');
        } catch (FiuuRequestFailed) {
            $this->assertSame(0, $payment->refresh()->refundable());
        }

        $reply = fn () => Http::response(['error_code' => 'PR016', 'error_desc' => 'Duplicate RefID found']);
        $payment->refund();
        $this->assertTrue($payment->refunds()->sole()->pending());

        // Any other refusal of the second try says nothing about the first.
        $reply = fn () => Http::response(['error_code' => 'PR015', 'error_desc' => 'Server is busy']);
        $payment->refund();
        $this->assertTrue($payment->refunds()->sole()->pending());
        $this->assertSame(0, $payment->refresh()->refundable());

        $reply = fn (Request $request) => Http::response($this->accepted($request));
        $payment->refund(5000);

        $this->assertSame('9001', $payment->refunds()->sole()->fiuu_id);
        $this->assertCount(1, array_unique($sent));
        $this->assertSame(5000, $payment->refresh()->refunded_amount);
    }

    public function test_refunds_cannot_add_up_to_more_than_the_payment(): void
    {
        $payment = $this->paid();
        $overlapped = false;

        // A second refund from a stale copy, while Fiuu still has the first.
        Http::fake(['*' => function (Request $request) use ($payment, &$overlapped) {
            if (! $overlapped) {
                $overlapped = true;

                try {
                    Transaction::find($payment->id)->refund(3000);
                    $this->fail('More went back than was paid.');
                } catch (FiuuRequestFailed) {
                }
            }

            return Http::response($this->accepted($request));
        }]);

        $payment->refund(4000);

        $this->assertTrue($overlapped);
        $this->assertSame(4000, $payment->refresh()->refunded_amount);

        foreach ([1001, 0, -500] as $amount) {
            try {
                $payment->refund($amount);
                $this->fail("Refunded {$amount} with 1000 left.");
            } catch (FiuuRequestFailed) {
            }
        }

        Http::assertSentCount(1);
    }

    public function test_a_voided_hold_is_not_paid_again_by_an_old_notice(): void
    {
        Event::fake([PaymentPaidLate::class]);
        Http::fake(['*' => Http::response(['StatCode' => '00', 'TranID' => '77001'])]);

        $hold = $this->createUser()->authorize(5000)->transaction();
        $this->notify($hold)->assertOk();
        $hold->refresh()->void();

        $this->notify($hold)->assertOk();

        $this->assertTrue($hold->refresh()->failed());
        Event::assertNotDispatched(PaymentPaidLate::class);
    }

    public function test_a_new_payment_on_a_voided_hold_is_announced(): void
    {
        Event::fake([PaymentPaidLate::class]);
        Http::fake(['*' => Http::response(['StatCode' => '00', 'TranID' => '77001'])]);

        $hold = $this->createUser()->authorize(5000)->transaction();
        $this->notify($hold)->assertOk();
        $hold->refresh()->void();

        $this->notify($hold, ['tranID' => '77002'])->assertOk();

        $this->assertSame('77002', $hold->refresh()->fiuu_id);
        Event::assertDispatchedTimes(PaymentPaidLate::class, 1);
    }

    /**
     * Two refunds of one amount are two refunds, once Fiuu is known to have the
     * first.
     */
    public function test_a_refund_found_by_its_status_is_not_reused_for_the_next(): void
    {
        $payment = $this->paid();
        $reply = fn () => Http::response('', 504);
        Http::fake(['*' => function (Request $request) use (&$reply) {
            return $reply($request);
        }]);

        try {
            $payment->refund(1000);
        } catch (FiuuRequestFailed) {
        }

        $reply = fn () => Http::response(['Status' => 'pending', 'RefundID' => '9000']);
        $payment->refunds()->sole()->refundStatus();

        $reply = fn (Request $request) => Http::response($this->accepted($request));
        $payment->refund(1000);

        $this->assertSame(['9000', '9001'], $payment->refunds()->orderBy('fiuu_id')->pluck('fiuu_id')->all());
        $this->assertSame(2000, $payment->refresh()->refunded_amount);
    }

    public function test_a_refund_fiuu_never_received_frees_its_money(): void
    {
        $payment = $this->paid();
        $reply = Http::response('', 504);
        Http::fake(['*' => function () use (&$reply) {
            return $reply;
        }]);

        try {
            $payment->refund(1000);
        } catch (FiuuRequestFailed) {
        }

        $reply = Http::response(['error_code' => 'INQ006', 'error_desc' => 'Unable to find refund transaction.']);

        // Too soon to tell: Fiuu may still be taking it in.
        $payment->refunds()->sole()->refundStatus();
        $this->assertSame(4000, $payment->refresh()->refundable());

        $this->travel(3)->hours();
        $this->artisan('cashier:renew')->assertSuccessful();

        $this->assertTrue($payment->refunds()->sole()->failed());
        $this->assertSame(5000, $payment->refresh()->refundable());
    }

    public function test_only_money_that_is_held_can_be_captured(): void
    {
        Http::fake(['*' => Http::response(['StatCode' => '00', 'TranID' => '77001'])]);

        $hold = $this->createUser()->authorize(5000)->transaction();
        $payment = $this->createUser(['email' => 'b@example.com'])->checkout(5000)->transaction();
        $this->notify($hold)->assertOk();
        $this->notify($payment)->assertOk();

        foreach ([[$payment, 5000], [$hold, 5001], [$hold, 0]] as [$transaction, $amount]) {
            try {
                $transaction->refresh()->capture($amount);
                $this->fail('Captured what was not held.');
            } catch (FiuuRequestFailed) {
            }
        }

        Http::assertNothingSent();
        $hold->capture();

        // And only once.
        $this->expectException(FiuuRequestFailed::class);
        $hold->capture();
    }

    public function test_a_signed_notice_cannot_be_respelt_or_sent_as_lists(): void
    {
        $payment = $this->createUser()->checkout(5000)->transaction();

        // Joined without a separator, "50.00" + "MYR" is also "50.0" + "0MYR".
        $this->notify($payment, ['amount' => '50.0', 'currency' => '0MYR'])->assertForbidden();

        foreach (['tranID', 'amount', 'currency', 'paydate', 'appcode'] as $field) {
            $this->post(route('cashier.notify'), [
                'orderid' => $payment->order_id, 'status' => '00', 'domain' => 'ACME', 'skey' => 'x',
                'tranID' => '1', $field => ['1'],
            ])->assertForbidden();
        }

        $this->assertTrue($payment->refresh()->pending());
    }

    public function test_a_sender_cannot_mark_their_payment_voided(): void
    {
        $payment = $this->createUser()->checkout(5000)->transaction();

        $this->notify($payment, ['status' => '11', 'error_desc' => Transaction::VOIDED])->assertOk();
        $this->notify($payment, ['tranID' => '77002'])->assertOk();

        $this->assertTrue($payment->refresh()->paid());
    }

    public function test_a_captured_hold_still_accepts_fiuus_notices(): void
    {
        Event::fake([FailureReportedAfterPaid::class]);
        Http::fake(['*' => Http::response(['StatCode' => '00', 'TranID' => '77001'])]);

        $hold = $this->createUser()->authorize(5000)->transaction();
        $this->notify($hold)->assertOk();
        $hold->refresh()->capture();

        $this->notify($hold, ['status' => '11'])->assertOk();

        $this->assertFalse($hold->refresh()->authorized());
        Event::assertDispatchedTimes(FailureReportedAfterPaid::class, 1);
    }

    public function test_authorize_only_records_a_hold(): void
    {
        $this->assertTrue($this->createUser()->checkout(5000)->authorizeOnly()->transaction()->authorized());
    }

    public function test_a_payment_cannot_be_settled_as_an_unknown_status(): void
    {
        $payment = $this->createUser()->checkout(5000)->transaction();

        $this->expectException(\InvalidArgumentException::class);

        $payment->settle('expired');
    }

    public function test_3ds_is_asked_for_in_the_payments_own_currency(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);

        $this->createUser()->checkout(5000, ['currency' => 'SGD'])->transaction()->asPayment()->authenticate();

        Http::assertSent(fn (Request $request) => $request['TxnCurrency'] === 'SGD'
            && $request['Signature'] === hash_hmac('sha256', '50.00ACME'.$request['ReferenceNo'].'SGD', 'f5bb0c8de146c67b44babbf4e6584cc0'));
    }
}

<?php

namespace OcGlobalTech\CashierFiuu\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use OcGlobalTech\CashierFiuu\Exceptions\FiuuRequestFailed;
use OcGlobalTech\CashierFiuu\Transaction;

class PaymentTest extends TestCase
{
    protected array $sent = [];

    /** What Fiuu says about the money when asked. */
    protected string $state = 'authorized';

    protected function transaction(string $type = Transaction::TYPE_AUTHORIZATION, string $status = Transaction::STATUS_PAID): Transaction
    {
        return $this->createUser()->transactions()->create([
            'order_id' => 'aut-1', 'fiuu_id' => '77001', 'type' => $type, 'status' => $status, 'amount' => 5000, 'currency' => 'MYR',
        ]);
    }

    /** @param  callable(): mixed  $answer  what a capture or a void gets back */
    protected function fiuu(callable $answer): void
    {
        Http::fake(function ($request) use ($answer) {
            if (str_contains($request->url(), 'q_by_tid')) {
                return Http::response($this->confirmation(
                    ['status' => '00', 'tranID' => '77001', 'orderid' => 'aut-1', 'amount' => '50.00', 'currency' => 'MYR'],
                    ['StatName' => $this->state]
                ));
            }

            $this->sent[] = str_contains($request->url(), 'capstxn') ? 'capture '.$request['amount'] : 'void';

            return $answer();
        });
    }

    protected function assertRefused(callable $action): void
    {
        try {
            $action();
        } catch (FiuuRequestFailed) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Fiuu was asked to do what it should not.');
    }

    public function test_a_hold_is_captured_once_even_through_an_outdated_copy(): void
    {
        $this->fiuu(fn () => Http::response(['StatCode' => '00']));
        $hold = $this->transaction();
        $outdated = Transaction::find($hold->id);

        $this->assertSame(5000, $hold->asPayment()->rawAmount());
        $hold->asPayment()->capture(3000);
        $this->assertSame(3000, $hold->refresh()->asPayment()->rawAmount());

        $this->assertRefused(fn () => $outdated->asPayment()->capture(2000));
        $this->assertRefused(fn () => Transaction::find($hold->id)->asPayment()->cancel());
        $this->assertSame(['capture 30.00'], $this->sent);
    }

    /**
     * Voiding by then would give back money that was taken on purpose.
     */
    public function test_an_outdated_copy_cannot_release_captured_money(): void
    {
        $this->fiuu(fn () => Http::response(['StatCode' => '00']));
        $hold = $this->transaction();
        $outdated = Transaction::find($hold->id);

        $hold->capture();
        $this->assertRefused(fn () => $outdated->asPayment()->cancel());

        $this->assertSame(['capture 50.00'], $this->sent);
        $this->assertTrue($hold->refresh()->paid());
    }

    public function test_a_copy_from_before_the_hold_cannot_release_captured_money(): void
    {
        $this->fiuu(fn () => Http::response(['StatCode' => '00']));
        $hold = $this->transaction();
        $hold->update(['status' => Transaction::STATUS_PENDING]);
        $outdated = Transaction::find($hold->id);
        $hold->update(['status' => Transaction::STATUS_PAID]);

        $hold->capture();
        $this->assertRefused(fn () => $outdated->void());

        $this->assertSame(['capture 50.00'], $this->sent);
    }

    public function test_only_held_money_within_the_amount_is_captured_or_released(): void
    {
        $this->fiuu(fn () => Http::response(['StatCode' => '00']));
        $hold = $this->transaction();

        foreach ([5001, 0, -1] as $amount) {
            $this->assertRefused(fn () => $hold->asPayment()->capture($amount));
        }

        foreach ([[Transaction::TYPE_AUTHORIZATION, Transaction::STATUS_PENDING], [Transaction::TYPE_CHECKOUT, Transaction::STATUS_PAID]] as [$type, $status]) {
            $hold->forceFill(['type' => $type, 'status' => $status])->save();

            $this->assertRefused(fn () => $hold->asPayment()->capture());
            $this->assertRefused(fn () => $hold->asPayment()->cancel());
        }

        $this->assertSame([], $this->sent);
    }

    /**
     * Fiuu takes a hold in parts, so sending it twice would take 40.00.
     */
    public function test_a_capture_whose_answer_was_lost_is_not_taken_twice(): void
    {
        $this->fiuu(fn () => throw new ConnectionException('timed out'));
        $hold = $this->transaction();

        try {
            $hold->capture(2000);
            $this->fail('The capture should have timed out.');
        } catch (ConnectionException) {
        }

        $this->assertRefused(fn () => $hold->refresh()->capture(3000));

        $this->state = 'captured';
        $hold->refresh()->capture();

        $this->assertSame(['capture 20.00'], $this->sent);
        $this->assertFalse($hold->refresh()->authorized());
        $this->assertSame(2000, $hold->amount);
    }

    public function test_a_capture_that_never_arrived_is_sent_again(): void
    {
        $up = false;
        $this->fiuu(function () use (&$up) {
            return $up ? Http::response(['StatCode' => '00']) : throw new ConnectionException('timed out');
        });
        $hold = $this->transaction();

        try {
            $hold->capture();
        } catch (ConnectionException) {
        }

        $up = true;
        $hold->capture();

        $this->assertSame(['capture 50.00', 'capture 50.00'], $this->sent);
        $this->assertFalse($hold->refresh()->authorized());
    }

    /**
     * The hold may still read "authorized" after a part of it was taken.
     */
    public function test_a_partial_capture_is_not_sent_again_on_a_guess(): void
    {
        $this->fiuu(fn () => throw new ConnectionException('timed out'));
        $hold = $this->transaction();

        try {
            $hold->capture(2000);
        } catch (ConnectionException) {
        }

        $this->assertRefused(fn () => $hold->capture());
        $this->assertRefused(fn () => $hold->capture(2000));
        $this->assertSame(['capture 20.00'], $this->sent);
    }

    public function test_a_refused_capture_leaves_the_whole_hold_to_capture(): void
    {
        $code = '23';
        $this->fiuu(function () use (&$code) {
            return Http::response(['StatCode' => $code]);
        });
        $hold = $this->transaction();

        $hold->capture(2000);
        $this->assertTrue($hold->refresh()->authorized());
        $this->assertNull($hold->payload);

        $code = '00';
        $hold->capture();
        $this->assertSame(5000, $hold->refresh()->amount);
    }

    public function test_a_released_hold_is_recorded_even_if_the_first_answer_was_lost(): void
    {
        $this->fiuu(fn () => Http::response(['StatCode' => '22']));
        $hold = $this->transaction();

        $hold->asPayment()->cancel();

        $this->assertTrue($hold->refresh()->failed());
        $this->assertRefused(fn () => $hold->asPayment()->cancel());
        $this->assertSame(['void'], $this->sent);
    }

    public function test_refreshing_a_payment_asks_fiuu_until_it_is_paid(): void
    {
        $this->state = 'captured';
        $this->fiuu(fn () => null);

        $payment = $this->transaction(Transaction::TYPE_CHECKOUT, Transaction::STATUS_PENDING)->asPayment();

        $this->assertTrue($payment->refresh()->isSuccessful());
        $payment->refresh();
        Http::assertSentCount(1);
    }
}

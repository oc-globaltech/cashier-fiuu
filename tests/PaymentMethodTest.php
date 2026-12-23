<?php

namespace OcGlobalTech\CashierFiuu\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use OcGlobalTech\CashierFiuu\Exceptions\InvalidPaymentMethod;
use OcGlobalTech\CashierFiuu\Fiuu;
use OcGlobalTech\CashierFiuu\PaymentMethod;
use OcGlobalTech\CashierFiuu\Transaction;

/**
 * A customer sees, charges and removes their own cards, and nobody else's.
 */
class PaymentMethodTest extends TestCase
{
    /** Pay for something with a card, the only way Fiuu hands one over. */
    protected function payWith(User $user, string $token, string $lastFour = '4242', ?Transaction $transaction = null): Transaction
    {
        $transaction ??= $user->checkout(2900)->transaction();

        $payload = [
            'nbcb' => '1', 'tranID' => (string) (77000 + $transaction->getKey()), 'orderid' => $transaction->order_id,
            'status' => '00', 'domain' => 'ACME', 'amount' => '29.00', 'currency' => 'MYR', 'appcode' => 'A1',
            'paydate' => '2026-01-01 12:00:00',
        ];
        $payload['skey'] = app(Fiuu::class)->notificationSkey($payload, 'secret');

        $this->fiuuPosts('cashier.notify', $payload, ['token' => $token, 'ccbrand' => 'Visa', 'cclast4' => $lastFour])->assertOk();

        $user->refresh();

        return $transaction->refresh();
    }

    protected function subscribed(User $user, array $attributes = [])
    {
        return $user->subscriptions()->create($attributes + [
            'type' => 'default', 'plan' => 'pro', 'fiuu_status' => 'active', 'fiuu_token' => $user->fiuu_token,
            'amount' => 2900, 'currency' => 'MYR', 'interval' => 'month', 'interval_count' => 1, 'quantity' => 1,
            'next_billing_at' => now()->subMinute(),
        ]);
    }

    public function test_each_card_a_customer_pays_with_is_saved_once(): void
    {
        $user = $this->createUser();

        foreach (['tok_a' => '1111', 'tok_b' => '2222'] as $token => $lastFour) {
            $this->payWith($user, $token, $lastFour);
            $this->payWith($user, $token, $lastFour);
        }

        $this->assertSame(['2222', '1111'], $user->paymentMethods()->map->lastFour()->all());
        $this->assertTrue($user->paymentMethods()[0]->isDefault());
        $this->assertFalse($user->paymentMethods()[1]->isDefault());
        $this->assertTrue($user->defaultPaymentMethod()->is($user->paymentMethods()[0]));
    }

    public function test_changing_the_default_card_moves_every_subscription(): void
    {
        $user = $this->createUser();
        $this->payWith($user, 'tok_a');
        $this->payWith($user, 'tok_b');
        $subscription = $this->subscribed($user);

        $user->updateDefaultPaymentMethod($user->paymentMethods()->last()->id);

        $this->assertSame('tok_a', $user->fresh()->fiuu_token);
        $this->assertSame('tok_a', $subscription->fresh()->fiuu_token);
    }

    public function test_another_customers_card_cannot_be_seen_used_or_removed(): void
    {
        Http::fake(['*' => Http::response(['status' => true])]);

        $victim = $this->createUser();
        $this->payWith($victim, 'tok_victim');
        $card = $victim->paymentMethods()->sole();

        $thief = $this->createUser(['email' => 'thief@example.com']);

        $this->assertCount(0, $thief->paymentMethods());
        $this->assertNull($thief->findPaymentMethod($card->id));
        $this->assertNull($victim->findPaymentMethod('1 or 1=1'));
        $this->assertNull($victim->findPaymentMethod('99999999999999999999'));

        foreach (['updateDefaultPaymentMethod', 'revokePaymentMethod', 'deletePaymentMethod'] as $method) {
            foreach ([$card, $card->id, new PaymentMethod(['token' => 'tok_victim'])] as $argument) {
                try {
                    $thief->{$method}($argument);
                    $this->fail("{$method}() accepted another customer's card.");
                } catch (InvalidPaymentMethod) {
                }
            }
        }

        $this->assertNull($thief->fresh()->fiuu_token);
        $this->assertSame('tok_victim', $victim->fresh()->fiuu_token);
        $this->assertCount(1, $victim->paymentMethods());
        Http::assertNothingSent();
    }

    public function test_a_card_can_only_be_added_if_fiuu_lists_it_for_the_customer(): void
    {
        Http::fake(['*' => Http::response(['status' => true, 'tokens' => [
            ['token' => 'tok_mine', 'bin4' => '0001', 'card_brand' => 'MASTERCARD'],
        ]])]);

        $user = $this->createUser();

        $this->assertSame('MASTERCARD •••• 0001', (string) $user->addPaymentMethod('tok_mine'));
        $this->assertFalse($user->hasDefaultPaymentMethod());
        Http::assertSent(fn ($request) => $request['action'] === 'GET_TOKEN' && $request['custID'] === (string) $user->id);

        foreach (['tok_victim', ''] as $token) {
            try {
                $user->addPaymentMethod($token);
                $this->fail('A card Fiuu does not list was saved.');
            } catch (InvalidPaymentMethod) {
            }
        }

        $this->assertCount(1, $user->paymentMethods());
    }

    public function test_the_token_stays_out_of_json(): void
    {
        $user = $this->createUser();
        $payment = $this->payWith($user, 'tok_secret');
        $payment->forceFill(['payload' => ['extraP' => '{"token":"tok_secret"}']])->save();
        $subscription = $this->subscribed($user);

        foreach ([$user, $user->paymentMethods(), $user->defaultPaymentMethod(), $subscription->fresh(), $payment->fresh(), $user->load('subscriptions')] as $thing) {
            $this->assertStringNotContainsString('tok_secret', $thing->toJson());
        }

        $this->assertSame(['id', 'brand', 'last_four'], array_keys($user->defaultPaymentMethod()->toArray()));
    }

    public function test_a_removed_card_is_withdrawn_at_fiuu_and_never_charged_again(): void
    {
        Http::fake(['*' => Http::response(['status' => true])]);

        $user = $this->createUser();
        $this->payWith($user, 'tok_a');
        $stale = User::find($user->id);
        $this->payWith($user, 'tok_b');
        $subscription = $this->subscribed($user);

        // Loaded before tok_b became the default.
        $this->assertTrue($stale->findPaymentMethod($user->defaultPaymentMethod()->id)->delete());

        Http::assertSent(fn ($request) => $request['action'] === 'DELETE_TOKEN' && $request['token'] === 'tok_b');
        $this->assertNull($user->fresh()->fiuu_token);
        $this->assertNull($subscription->fresh()->fiuu_token);
        $this->assertSame(['tok_a'], PaymentMethod::pluck('token')->all());

        $this->artisan('cashier:renew')->assertSuccessful();
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'Recurring'));
    }

    public function test_removing_one_card_leaves_the_others_alone(): void
    {
        Http::fake(['*' => Http::response(['status' => true])]);

        $user = $this->createUser();
        $this->payWith($user, 'tok_a');
        $this->payWith($user, 'tok_b');
        $subscription = $this->subscribed($user);

        $user->revokePaymentMethod($user->paymentMethods()->last());

        $this->assertSame('tok_b', $user->fresh()->fiuu_token);
        $this->assertSame('tok_b', $subscription->fresh()->fiuu_token);
        $this->assertCount(1, $user->paymentMethods());
    }

    public function test_a_card_fiuu_could_not_withdraw_is_gone_here_and_tried_again(): void
    {
        $up = false;
        $asked = 0;
        Http::fake(['*' => function () use (&$up, &$asked) {
            $asked++;

            return $up ? Http::response(['status' => 'false', 'error_code' => 'TK05']) : Http::response('', 503);
        }]);

        $user = $this->createUser();
        $this->payWith($user, 'tok_a');

        $this->assertFalse($user->revokePaymentMethod()['status']);

        $this->assertFalse($user->fresh()->hasDefaultPaymentMethod());
        $this->assertCount(0, $user->paymentMethods());

        $this->artisan('cashier:renew')->assertSuccessful();
        $this->assertSame(1, $asked);

        $this->travel(2)->days();
        $up = true;
        $this->artisan('cashier:renew')->assertSuccessful();

        $this->assertSame(2, $asked);
        $this->assertSame(0, PaymentMethod::count());
    }

    /**
     * Withdrawing it would stop the other customer's renewals.
     */
    public function test_a_card_two_customers_share_is_only_withdrawn_for_the_last_one(): void
    {
        Http::fake(['*' => Http::response(['status' => true])]);

        $first = $this->createUser();
        $second = $this->createUser(['email' => 'b@example.com']);
        $this->payWith($first, 'tok_family');
        $this->payWith($second, 'tok_family');

        $first->revokePaymentMethod();
        Http::assertNothingSent();
        $this->assertNull($first->fresh()->fiuu_token);
        $this->assertSame('tok_family', $second->fresh()->fiuu_token);

        $second->revokePaymentMethod();
        Http::assertSentCount(1);
    }

    public function test_a_payment_from_before_the_removal_does_not_bring_the_card_back(): void
    {
        Http::fake(['*' => Http::response('', 503)]);

        $user = $this->createUser();
        $this->payWith($user, 'tok_a');
        $before = $user->checkout(2900)->transaction();

        $this->travel(5)->minutes();
        $user->revokePaymentMethod();
        $this->payWith($user, 'tok_a', '4242', $before);

        $this->assertTrue($before->paid());
        $this->assertFalse($user->hasDefaultPaymentMethod());
        $this->assertCount(0, $user->paymentMethods());

        // Paying with it again is the customer's own choice.
        $this->travel(5)->minutes();
        $this->payWith($user, 'tok_a');
        $this->assertCount(1, $user->paymentMethods());
    }

    public function test_a_payment_is_recorded_without_the_cards_table(): void
    {
        Schema::drop('fiuu_payment_methods');

        $user = $this->createUser();
        $payment = $this->payWith($user, 'tok_a');

        $this->assertTrue($payment->paid());
        $this->assertSame('tok_a', $user->fiuu_token);

        $this->artisan('cashier:renew')->assertSuccessful();
        $this->artisan('cashier:check', ['--offline' => true])->expectsOutputToContain('table is missing')->assertFailed();
    }

    public function test_the_migration_takes_over_the_card_1x_kept(): void
    {
        $migration = require __DIR__.'/../database/migrations/2024_01_01_000005_create_fiuu_payment_methods_table.php';
        $migration->down();

        DB::table('users')->insert([
            ['email' => 'a@example.com', 'fiuu_token' => 'tok_old', 'fiuu_card_brand' => 'Visa', 'fiuu_card_last_four' => '1111'],
            ['email' => 'b@example.com', 'fiuu_token' => null, 'fiuu_card_brand' => null, 'fiuu_card_last_four' => null],
        ]);

        $migration->up();

        $this->assertSame(1, PaymentMethod::count());
        $this->assertSame('Visa •••• 1111', (string) User::where('email', 'a@example.com')->sole()->paymentMethods()->sole());
    }
}

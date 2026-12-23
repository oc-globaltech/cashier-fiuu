<?php

namespace OcGlobalTech\CashierFiuu\Tests;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use OcGlobalTech\CashierFiuu\PaymentMethod;

class CardLeftoversTest extends TestCase
{
    /**
     * The message of a failed query holds the values, and goes to the log.
     */
    public function test_a_card_that_cannot_be_stored_keeps_its_token_out_of_the_error(): void
    {
        $user = $this->createUser();
        $order = $user->checkout(2900)->transaction();
        $user->updateDefaultPaymentMethodFromExtraP(['token' => 'tok_secret_1']);
        Schema::rename('subscriptions', 'subscriptions_elsewhere');

        foreach ([
            fn () => $order->storeToken(['token' => 'tok_secret_2']),
            fn () => $user->updateDefaultPaymentMethod($user->paymentMethods()->first()),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('The failed query went unnoticed.');
            } catch (\RuntimeException $e) {
                $this->assertStringNotContainsString('tok_secret', (string) $e);
            }
        }
    }

    public function test_the_card_of_a_deleted_customer_can_still_be_removed(): void
    {
        Http::fake(['*' => Http::response(['status' => true])]);
        $user = $this->createUser();
        $user->updateDefaultPaymentMethodFromExtraP(['token' => 'tok_1']);
        $user->newQuery()->whereKey($user->id)->delete();

        PaymentMethod::sole()->delete();

        $this->assertNotNull(PaymentMethod::sole()->withdrawn_at);
    }
}

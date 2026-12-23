<?php

namespace OcGlobalTech\CashierFiuu\Tests;

use Illuminate\Support\Facades\Http;
use OcGlobalTech\CashierFiuu\Cashier;
use OcGlobalTech\CashierFiuu\Transaction;

/**
 * Fiuu blocks callers that ask too often.
 */
class LookupTest extends TestCase
{
    protected function row(string $type, array $overrides = []): Transaction
    {
        static $id = 0;
        $id++;

        $row = $this->createUser(['email' => "{$id}@example.com"])->transactions()->create($overrides + [
            'order_id' => "row-{$id}", 'type' => $type, 'status' => Transaction::STATUS_PENDING, 'amount' => 2900, 'currency' => 'MYR',
        ]);
        $row->forceFill(['created_at' => now()->subHours(3), 'updated_at' => now()->subHours(3)])->saveQuietly();

        return $row;
    }

    public function test_the_renewal_command_leaves_a_pause_between_all_its_lookups(): void
    {
        config(['cashier-fiuu.requery_pause' => 0.2]);

        $asked = [];
        Http::fake(function ($request) use (&$asked) {
            $asked[basename($request->url())] = hrtime(true) / 1e9;

            return Http::response('', 500);
        });

        $this->row(Transaction::TYPE_REFUND);
        $this->row(Transaction::TYPE_CHECKOUT);
        $this->row(Transaction::TYPE_CHARGE, ['fiuu_id' => '77001']);

        $this->artisan('cashier:renew');

        $this->assertEqualsCanonicalizing(['q_by_refID.php', 'q_by_oid.php', 'q_by_tid.php'], array_keys($asked));

        $times = array_values($asked);
        $this->assertGreaterThanOrEqual(0.19, $times[1] - $times[0]);
        $this->assertGreaterThanOrEqual(0.19, $times[2] - $times[1]);

        // A webhook must not be kept waiting afterwards.
        $before = hrtime(true) / 1e9;
        foreach ([1, 2] as $_) {
            try {
                Cashier::fiuu()->requery('77001', '29.00');
            } catch (\Throwable) {
            }
        }
        $this->assertLessThan(0.15, hrtime(true) / 1e9 - $before);
    }

    public function test_the_command_stops_asking_once_fiuu_blocks_it(): void
    {
        foreach ([
            Http::response('{"error_code":"Q99","error_desc":"Service blocked due to massive connection. Please send only 1 request every 5 minutes."}'),
            Http::response('Service blocked due to massive connection.'),
            Http::response('', 429),
        ] as $answer) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake(['*' => $answer]);

            // One old enough to be written off: being blocked is no answer.
            $old = $this->row(Transaction::TYPE_CHECKOUT);
            $old->forceFill(['created_at' => now()->subDays(3)])->saveQuietly();
            $this->row(Transaction::TYPE_CHECKOUT);
            $this->row(Transaction::TYPE_REFUND);

            $this->artisan('cashier:renew')->assertFailed();

            Http::assertSentCount(1);
            $this->assertTrue($old->refresh()->pending());
            Transaction::query()->delete();
        }
    }

    /**
     * Fiuu answers with the name the customer paid under.
     */
    public function test_a_customer_cannot_pass_their_name_off_as_a_block(): void
    {
        Http::fake(['*' => Http::response(['BillingName' => 'massive connection Q99', 'StatCode' => '11'])]);

        $this->assertSame('11', Cashier::fiuu()->requery('77001', '29.00')['StatCode']);
    }
}

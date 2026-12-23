<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OcGlobalTech\CashierFiuu\Cashier;

return new class extends Migration
{
    public function up(): void
    {
        $customer = new Cashier::$customerModel;
        $owner = $customer->getForeignKey();

        Schema::create('fiuu_payment_methods', function (Blueprint $table) use ($owner) {
            $table->id();
            $table->foreignIdFor(Cashier::$customerModel);
            $table->string('token')->index();
            $table->string('brand')->nullable();
            $table->string('last_four', 4)->nullable();
            // A removed card keeps its row, or a payment from before the removal
            // would bring it back when it is confirmed.
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();

            $table->unique([$owner, 'token']);
        });

        // The one card 1.x kept for each customer.
        if (Schema::hasColumn($customer->getTable(), 'fiuu_token')) {
            DB::table('fiuu_payment_methods')->insertUsing(
                [$owner, 'token', 'brand', 'last_four', 'created_at', 'updated_at'],
                DB::table($customer->getTable())
                    ->select([$customer->getKeyName(), 'fiuu_token', 'fiuu_card_brand', 'fiuu_card_last_four'])
                    ->selectRaw('CURRENT_TIMESTAMP, CURRENT_TIMESTAMP')
                    ->whereNotNull('fiuu_token')
                    ->where('fiuu_token', '!=', '')
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fiuu_payment_methods');
    }
};

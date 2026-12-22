<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use OcGlobalTech\CashierFiuu\Cashier;

return new class extends Migration
{
    public function up(): void
    {
        $owner = (new Cashier::$customerModel)->getForeignKey();

        Schema::create('transactions', function (Blueprint $table) use ($owner) {
            // The key takes the type the model uses: integer, UUID or ULID.
            (new Cashier::$transactionModel)->getKeyType() === 'int'
                ? $table->id()
                : $table->foreignIdFor(Cashier::$transactionModel, 'id')->primary();
            $table->foreignIdFor(Cashier::$customerModel)->nullable();
            $table->foreignIdFor(Cashier::$subscriptionModel, 'subscription_id')->nullable();
            $table->string('order_id')->unique();
            $table->string('fiuu_id')->nullable()->index();
            $table->string('type');
            $table->string('status');
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('refunded_amount')->default(0);
            $table->string('currency', 3);
            $table->string('channel')->nullable();
            $table->string('appcode')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_description')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index([$owner, 'status']);
            $table->index(['subscription_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};

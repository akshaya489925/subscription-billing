<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('merchant_id');
            $table->foreignId('customer_id');
            $table->foreignId('plan_id');
            $table->dateTime('started_at', 6);
            $table->dateTime('cycle_start_at', 6);
            $table->dateTime('cycle_end_at', 6);
            $table->dateTime('cancelled_at', 6)->nullable();
            $table->enum('status', ['active', 'cancelled', 'expired'])->default('active');
            // A NULL key allows any number of historical subscriptions.
            $table->unsignedBigInteger('active_customer_id')->nullable()
                ->storedAs("CASE WHEN status = 'active' THEN customer_id ELSE NULL END");
            $table->timestamps(6);

            $table->unique('active_customer_id');
            $table->unique(['merchant_id', 'id']);
            $table->unique(['merchant_id', 'customer_id', 'id']);
            $table->index(['merchant_id', 'plan_id']);
            $table->index(['merchant_id', 'status']);
            $table->index(['status', 'cycle_end_at']);
            $table->foreign(['merchant_id', 'customer_id'])->references(['merchant_id', 'id'])
                ->on('customers')->restrictOnDelete();
            $table->foreign(['merchant_id', 'plan_id'])->references(['merchant_id', 'id'])
                ->on('plans')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
    }
};

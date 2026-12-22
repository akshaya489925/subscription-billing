<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_periods', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('merchant_id');
            $table->foreignId('subscription_id');
            $table->foreignId('plan_id');
            $table->string('plan_name');
            $table->decimal('base_price', 12, 2);
            $table->unsignedBigInteger('included_units');
            $table->decimal('overage_rate', 12, 6);
            $table->enum('billing_cycle', ['monthly', 'yearly']);
            $table->dateTime('effective_from', 6);
            $table->dateTime('effective_to', 6)->nullable();
            $table->unsignedBigInteger('open_subscription_id')->nullable()
                ->storedAs('CASE WHEN effective_to IS NULL THEN subscription_id ELSE NULL END');
            $table->timestamps(6);

            $table->unique('open_subscription_id');
            $table->unique(['subscription_id', 'id'], 'periods_subscription_id_key');
            $table->unique(['subscription_id', 'effective_from'], 'periods_subscription_start_key');
            $table->index(['subscription_id', 'effective_from', 'effective_to'], 'periods_effective_range_idx');
            $table->index(['merchant_id', 'subscription_id'], 'periods_merchant_subscription_idx');
            $table->index(['merchant_id', 'plan_id'], 'periods_merchant_plan_idx');
            $table->foreign(['merchant_id', 'subscription_id'], 'periods_merchant_subscription_fk')
                ->references(['merchant_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->foreign(['merchant_id', 'plan_id'], 'periods_merchant_plan_fk')
                ->references(['merchant_id', 'id'])->on('plans')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_periods');
    }
};

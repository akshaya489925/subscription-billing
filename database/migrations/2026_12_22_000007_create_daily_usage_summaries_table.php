<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_usage_summaries', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('merchant_id');
            $table->foreignId('customer_id');
            $table->foreignId('subscription_id');
            $table->foreignId('subscription_period_id');
            $table->date('usage_date');
            $table->unsignedBigInteger('total_units');
            $table->unsignedBigInteger('event_count');
            $table->timestamps();

            $table->unique(['subscription_period_id', 'usage_date'], 'daily_usage_period_date_key');
            $table->index(['merchant_id', 'usage_date', 'customer_id'], 'daily_usage_merchant_date_customer_idx');
            $table->index(['merchant_id', 'customer_id', 'subscription_id'], 'daily_usage_subscription_idx');
            $table->index(['subscription_id', 'subscription_period_id'], 'daily_usage_subscription_period_idx');
            $table->foreign(['merchant_id', 'customer_id', 'subscription_id'], 'daily_usage_subscription_fk')
                ->references(['merchant_id', 'customer_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->foreign(['subscription_id', 'subscription_period_id'], 'daily_usage_subscription_period_fk')
                ->references(['subscription_id', 'id'])->on('subscription_periods')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_usage_summaries');
    }
};

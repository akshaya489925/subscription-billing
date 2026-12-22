<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usage_events', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('merchant_id');
            $table->foreignId('customer_id');
            $table->foreignId('subscription_id');
            $table->foreignId('subscription_period_id');
            $eventId = $table->string('event_id', 100);
            if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                $eventId->charset('utf8mb4')->collation('utf8mb4_bin');
            }
            $table->unsignedBigInteger('units');
            $table->dateTime('occurred_at', 6);
            $table->date('usage_date');
            $table->dateTime('created_at', 6);

            $table->unique(['merchant_id', 'event_id']);
            $table->index(['merchant_id', 'usage_date', 'customer_id'], 'usage_events_merchant_date_customer_idx');
            $table->index(['subscription_period_id', 'usage_date'], 'usage_events_period_date_idx');
            $table->index(['usage_date', 'id'], 'usage_events_date_id_idx');
            $table->index(['merchant_id', 'customer_id', 'subscription_id'], 'usage_events_subscription_idx');
            $table->index(['subscription_id', 'subscription_period_id'], 'usage_events_subscription_period_idx');
            $table->foreign(['merchant_id', 'customer_id', 'subscription_id'], 'usage_events_subscription_fk')
                ->references(['merchant_id', 'customer_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->foreign(['subscription_id', 'subscription_period_id'], 'usage_events_subscription_period_fk')
                ->references(['subscription_id', 'id'])->on('subscription_periods')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usage_events');
    }
};

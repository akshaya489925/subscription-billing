<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_plan_changes', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('merchant_id');
            $table->foreignId('subscription_id');
            $table->foreignId('plan_id');
            $table->string('plan_name');
            $table->enum('billing_cycle', ['monthly', 'yearly']);
            $table->enum('status', ['scheduled', 'applied', 'superseded', 'cancelled', 'skipped']);
            $table->dateTime('requested_at', 6);
            $table->dateTime('effective_at', 6);
            $table->dateTime('resolved_at', 6)->nullable();
            $table->timestamps(6);

            $table->unsignedBigInteger('pending_subscription_id')->nullable()
                ->storedAs("CASE WHEN status = 'scheduled' THEN subscription_id ELSE NULL END");
            $table->unique('pending_subscription_id', 'plan_changes_pending_subscription_key');
            $table->index(['subscription_id', 'status'], 'plan_changes_subscription_status_idx');
            $table->index(['merchant_id', 'subscription_id'], 'plan_changes_merchant_subscription_idx');
            $table->index(['merchant_id', 'plan_id'], 'plan_changes_merchant_plan_idx');
            $table->foreign(['merchant_id', 'subscription_id'], 'plan_changes_merchant_subscription_fk')
                ->references(['merchant_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->foreign(['merchant_id', 'plan_id'], 'plan_changes_merchant_plan_fk')
                ->references(['merchant_id', 'id'])->on('plans')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_plan_changes');
    }
};

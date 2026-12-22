<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('merchant_id');
            $table->foreignId('customer_id');
            $table->foreignId('subscription_id');
            $table->string('invoice_number', 64);
            $table->dateTime('cycle_start_at', 6);
            $table->dateTime('cycle_end_at', 6);
            $table->decimal('base_amount', 14, 2);
            $table->decimal('overage_amount', 14, 2);
            $table->decimal('total_amount', 14, 2);
            $table->unsignedBigInteger('total_units');
            $table->enum('status', ['issued', 'paid', 'void'])->default('issued');
            $table->dateTime('generated_at', 6);
            $table->timestamps(6);

            $table->unique(['subscription_id', 'cycle_start_at', 'cycle_end_at'], 'invoices_subscription_cycle_key');
            $table->unique(['merchant_id', 'invoice_number']);
            $table->unique(['subscription_id', 'id']);
            $table->index(['merchant_id', 'customer_id', 'subscription_id'], 'invoices_subscription_idx');
            $table->index(['merchant_id', 'generated_at']);
            $table->index(['merchant_id', 'customer_id', 'generated_at'], 'invoices_customer_history_idx');
            $table->foreign(['merchant_id', 'customer_id', 'subscription_id'], 'invoices_subscription_fk')
                ->references(['merchant_id', 'customer_id', 'id'])->on('subscriptions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoices');
    }
};

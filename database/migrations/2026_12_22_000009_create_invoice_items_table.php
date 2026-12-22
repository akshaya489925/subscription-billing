<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_items', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('invoice_id');
            $table->foreignId('subscription_id');
            $table->foreignId('subscription_period_id');
            $table->string('description');
            $table->dateTime('period_start_at', 6);
            $table->dateTime('period_end_at', 6);
            $table->decimal('base_amount', 14, 2);
            $table->decimal('included_units', 20, 6);
            $table->unsignedBigInteger('used_units');
            $table->decimal('overage_units', 20, 6);
            $table->decimal('overage_rate', 12, 6);
            $table->decimal('overage_amount', 14, 2);
            $table->decimal('total_amount', 14, 2);
            $table->timestamps(6);

            $table->unique(['invoice_id', 'subscription_period_id'], 'invoice_items_invoice_period_key');
            $table->index(['subscription_id', 'invoice_id']);
            $table->index(['subscription_id', 'subscription_period_id'], 'invoice_items_subscription_period_idx');
            $table->foreign(['subscription_id', 'invoice_id'], 'invoice_items_subscription_invoice_fk')
                ->references(['subscription_id', 'id'])->on('invoices')->restrictOnDelete();
            $table->foreign(['subscription_id', 'subscription_period_id'], 'invoice_items_subscription_period_fk')
                ->references(['subscription_id', 'id'])->on('subscription_periods')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_items');
    }
};

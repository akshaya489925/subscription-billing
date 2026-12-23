<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usage_aggregation_scopes', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('merchant_id')->constrained()->restrictOnDelete();
            $table->date('usage_date');
            $table->unsignedBigInteger('source_event_count')->nullable();
            $table->dateTime('completed_at', 6)->nullable();
            $table->unique(['merchant_id', 'usage_date']);
        });

        Schema::create('usage_aggregation_staging', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->foreignId('scope_id')->constrained('usage_aggregation_scopes')->restrictOnDelete();
            $table->unsignedBigInteger('subscription_period_id');
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('subscription_id');
            $table->unsignedBigInteger('total_units');
            $table->unsignedBigInteger('event_count');
            $table->primary(['scope_id', 'subscription_period_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usage_aggregation_staging');
        Schema::dropIfExists('usage_aggregation_scopes');
    }
};

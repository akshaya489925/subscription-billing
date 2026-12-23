<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usage_events', function (Blueprint $table) {
            $table->index(['usage_date', 'merchant_id', 'id'], 'usage_events_date_merchant_id_idx');
            $table->dropIndex('usage_events_date_id_idx');
        });
    }

    public function down(): void
    {
        Schema::table('usage_events', function (Blueprint $table) {
            $table->index(['usage_date', 'id'], 'usage_events_date_id_idx');
            $table->dropIndex('usage_events_date_merchant_id_idx');
        });
    }
};

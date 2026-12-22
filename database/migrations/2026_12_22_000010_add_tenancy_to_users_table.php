<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('merchant_id')->nullable()->constrained()->restrictOnDelete();
            $table->enum('role', ['super_admin', 'merchant_admin'])->nullable();
            $table->boolean('is_active')->default(false);
            $table->index(['merchant_id', 'role', 'is_active'], 'users_merchant_role_active_idx');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['merchant_id']);
            $table->dropIndex('users_merchant_role_active_idx');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['merchant_id', 'role', 'is_active']);
        });
    }
};

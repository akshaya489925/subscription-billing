<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dateTime('finalized_at', 6)->nullable();
            $table->json('billing_parties')->nullable();
            $table->char('currency', 3)->default('INR');
        });

        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->decimal('original_base_price', 12, 2)->nullable();
            $table->unsignedBigInteger('original_included_units')->nullable();
        });

        Schema::table('subscription_periods', function (Blueprint $table): void {
            $table->index(['subscription_id', 'cycle_end_at', 'cycle_start_at'], 'periods_billing_cycle_idx');
        });

        DB::table('invoices')->update(['finalized_at' => DB::raw('generated_at')]);
        $this->protectFinancialRecords();
    }

    public function down(): void
    {
        foreach (['invoices_immutable_update', 'invoices_immutable_delete', 'invoices_sealed_insert', 'invoice_items_immutable_update',
            'invoice_items_immutable_delete', 'invoice_items_sealed_insert'] as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }

        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn(['finalized_at', 'billing_parties', 'currency']));
        Schema::table('invoice_items', fn (Blueprint $table) => $table->dropColumn(['original_base_price', 'original_included_units']));
        Schema::table('subscription_periods', fn (Blueprint $table) => $table->dropIndex('periods_billing_cycle_idx'));
    }

    private function protectFinancialRecords(): void
    {
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        foreach ([
            ['invoices_immutable_update', 'UPDATE', 'invoices', 'OLD.finalized_at IS NOT NULL'],
            ['invoices_immutable_delete', 'DELETE', 'invoices', '1 = 1'],
            ['invoice_items_immutable_update', 'UPDATE', 'invoice_items', '1 = 1'],
            ['invoice_items_immutable_delete', 'DELETE', 'invoice_items', '1 = 1'],
        ] as [$name, $action, $table, $condition]) {
            $body = $sqlite
                ? "WHEN {$condition} BEGIN SELECT RAISE(ABORT, 'Financial records are immutable'); END"
                : "BEGIN IF {$condition} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Financial records are immutable'; END IF; END";
            DB::unprepared("CREATE TRIGGER {$name} BEFORE {$action} ON {$table} FOR EACH ROW {$body}");
        }

        if ($sqlite) {
            // SQLite REPLACE can perform an implicit delete without invoking its DELETE trigger.
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER invoices_sealed_insert BEFORE INSERT ON invoices FOR EACH ROW
                WHEN EXISTS (
                    SELECT 1 FROM invoices WHERE finalized_at IS NOT NULL AND (
                        id = NEW.id OR (merchant_id = NEW.merchant_id AND invoice_number = NEW.invoice_number)
                        OR (subscription_id = NEW.subscription_id AND cycle_start_at = NEW.cycle_start_at AND cycle_end_at = NEW.cycle_end_at)
                    )
                )
                BEGIN SELECT RAISE(ABORT, 'Financial records are immutable'); END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER invoice_items_sealed_insert BEFORE INSERT ON invoice_items FOR EACH ROW
                WHEN EXISTS (SELECT 1 FROM invoices WHERE id = NEW.invoice_id AND finalized_at IS NOT NULL)
                    OR EXISTS (
                        SELECT 1 FROM invoice_items JOIN invoices ON invoices.id = invoice_items.invoice_id
                        WHERE invoice_items.id = NEW.id AND invoices.finalized_at IS NOT NULL
                    )
                BEGIN SELECT RAISE(ABORT, 'A finalized invoice cannot accept items'); END
                SQL);

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER invoice_items_sealed_insert BEFORE INSERT ON invoice_items FOR EACH ROW
            BEGIN
                DECLARE sealed_at DATETIME(6);
                SELECT finalized_at INTO sealed_at FROM invoices WHERE id = NEW.invoice_id FOR UPDATE;
                IF sealed_at IS NOT NULL THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A finalized invoice cannot accept items';
                END IF;
            END
            SQL);
    }
};

<?php

use App\Services\InvoiceService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $database, $merchantId, $subscriptionId, $mode] = $argv;

config([
    'database.default' => 'invoice_race',
    'database.connections.invoice_race' => [
        'driver' => 'sqlite',
        'database' => $database,
        'foreign_key_constraints' => true,
        'busy_timeout' => $mode === 'contend' ? 150 : 10000,
    ],
]);
Date::setTestNow(CarbonImmutable::parse('2026-07-04T00:00:00Z'));

if ($mode === 'hold') {
    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with($query->sql, 'update "invoices" set "finalized_at"')) {
            fwrite(STDOUT, "invoice sealed\n");
            fflush(STDOUT);
            if (fgets(STDIN) === false) {
                throw new RuntimeException('Invoice test barrier closed early.');
            }
        }
    });
}

try {
    $invoice = app(InvoiceService::class)->generate(
        (int) $merchantId, (int) $subscriptionId,
        CarbonImmutable::parse('2026-06-01', 'UTC'), CarbonImmutable::parse('2026-07-01', 'UTC'),
    );
    echo json_encode(['invoice_id' => $invoice->id], JSON_THROW_ON_ERROR), PHP_EOL;
} catch (QueryException $exception) {
    if ($mode !== 'contend' || ! str_contains($exception->getMessage(), 'database is locked')) {
        throw $exception;
    }
    echo json_encode(['status' => 'locked'], JSON_THROW_ON_ERROR), PHP_EOL;
}

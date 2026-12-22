<?php

use App\Services\UsageIngestionService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $database, $merchantId, $customerId, $timestamp, $units] = $argv;

config([
    'database.default' => 'usage_race',
    'database.connections.usage_race' => [
        'driver' => 'sqlite',
        'database' => $database,
        'foreign_key_constraints' => true,
        'busy_timeout' => 10000,
        'transaction_mode' => 'IMMEDIATE',
    ],
]);

$ready = false;
$inserts = 0;
DB::listen(function (QueryExecuted $query) use (&$ready): void {
    if (! $ready && str_contains($query->sql, 'from "usage_events"')) {
        $ready = true;
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (fgets(STDIN) === false) {
            throw new RuntimeException('Race test barrier closed early.');
        }
    }
});
DB::connection()->beforeExecuting(function (string $sql) use (&$inserts): void {
    if (str_starts_with($sql, 'insert into "usage_events"')) {
        $inserts++;
    }
});

try {
    $result = app(UsageIngestionService::class)->ingest(
        (int) $merchantId, 'concurrent-usage', (int) $customerId, (int) $units, CarbonImmutable::parse($timestamp),
    );
    $status = $result['duplicate'] ? 'replay' : 'created';
} catch (ConflictHttpException) {
    $status = 'conflict';
}

echo json_encode(['status' => $status, 'inserts' => $inserts], JSON_THROW_ON_ERROR), PHP_EOL;

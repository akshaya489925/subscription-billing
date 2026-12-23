<?php

use App\Services\UsageAggregationService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $database, $merchantId, $date, $mode] = $argv;

config([
    'database.default' => 'aggregation_race',
    'database.connections.aggregation_race' => [
        'driver' => 'sqlite',
        'database' => $database,
        'foreign_key_constraints' => true,
        'busy_timeout' => $mode === 'contend' ? 150 : 10000,
    ],
]);

if ($mode === 'hold') {
    DB::listen(function (QueryExecuted $query): void {
        if (str_contains($query->sql, 'max("id")') && str_contains($query->sql, 'from "usage_events"')) {
            fwrite(STDOUT, "snapshot locked\n");
            fflush(STDOUT);
            if (fgets(STDIN) === false) {
                throw new RuntimeException('Aggregation test barrier closed early.');
            }
        }
    });
}

try {
    $result = app(UsageAggregationService::class)->aggregate((int) $merchantId, $date);
    echo json_encode(['status' => 'published'] + $result, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (QueryException $exception) {
    if ($mode !== 'contend' || ! str_contains($exception->getMessage(), 'database is locked')) {
        throw $exception;
    }

    echo json_encode(['status' => 'locked'], JSON_THROW_ON_ERROR), PHP_EOL;
}

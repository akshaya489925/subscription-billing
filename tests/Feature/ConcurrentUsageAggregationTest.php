<?php

namespace Tests\Feature;

use App\Models\DailyUsageSummary;
use App\Services\UsageAggregationService;
use App\Services\UsageIngestionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\Support\UsageFixtures;
use Tests\TestCase;

class ConcurrentUsageAggregationTest extends TestCase
{
    public function test_database_lock_blocks_a_competing_worker_and_its_retry_reads_newer_usage(): void
    {
        $database = tempnam(sys_get_temp_dir(), 'aggregation_race_');
        $this->assertIsString($database);
        $worker = null;
        $input = new InputStream;

        try {
            config([
                'database.default' => 'aggregation_race_setup',
                'database.connections.aggregation_race_setup' => [
                    'driver' => 'sqlite',
                    'database' => $database,
                    'foreign_key_constraints' => true,
                ],
            ]);
            $this->artisan('migrate', ['--database' => 'aggregation_race_setup'])->assertSuccessful();
            $this->travelTo(CarbonImmutable::parse('2026-12-17T10:00:00Z'));
            $subscription = UsageFixtures::create();
            $usage = app(UsageIngestionService::class);
            $occurredAt = now('UTC')->toImmutable();
            $merchantId = (int) $subscription->merchant_id;
            $customerId = (int) $subscription->customer_id;
            $date = '2026-12-17';

            $usage->ingest($merchantId, 'first', $customerId, 3, $occurredAt);
            app(UsageAggregationService::class)->aggregate($merchantId, $date);
            $usage->ingest($merchantId, 'second', $customerId, 7, $occurredAt);
            $worker = $this->worker($database, $merchantId, $date, 'hold', $input);
            $worker->start();
            $this->assertTrue(
                $worker->waitUntil(fn ($type, $output) => str_contains($output, 'snapshot locked')),
                $worker->getErrorOutput().$worker->getOutput(),
            );

            $contender = $this->worker($database, $merchantId, $date, 'contend');
            $contender->mustRun();
            $this->assertSame(['status' => 'locked'], json_decode(trim($contender->getOutput()), true, flags: JSON_THROW_ON_ERROR));
            $this->assertSame(3, DailyUsageSummary::sole()->total_units);

            $input->write("publish\n");
            $input->close();
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
            $this->assertSame(10, DailyUsageSummary::sole()->total_units);

            $usage->ingest($merchantId, 'third', $customerId, 5, $occurredAt);
            $retry = $this->worker($database, $merchantId, $date, 'retry');
            $retry->mustRun();

            $this->assertSame([
                'status' => 'published', 'source_events' => 3, 'summaries_written' => 1, 'finalized_groups' => 0,
            ], json_decode(trim($retry->getOutput()), true, flags: JSON_THROW_ON_ERROR));
            $this->assertSame(15, DailyUsageSummary::sole()->total_units);
            $this->assertDatabaseCount('daily_usage_summaries', 1, 'aggregation_race_setup');
            $this->assertDatabaseCount('usage_aggregation_staging', 0, 'aggregation_race_setup');
        } finally {
            $input->close();
            $worker?->stop();
            DB::purge('aggregation_race_setup');
            unlink($database);
        }
    }

    private function worker(string $database, int $merchantId, string $date, string $mode, ?InputStream $input = null): Process
    {
        return new Process([
            PHP_BINARY, base_path('tests/Support/aggregation-race-worker.php'), $database,
            (string) $merchantId, $date, $mode,
        ], base_path(), null, $input, 20);
    }
}

<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\Support\UsageFixtures;
use Tests\TestCase;

class ConcurrentUsageIngestionTest extends TestCase
{
    public static function submissions(): array
    {
        return [
            'identical' => [2, 'replay'],
            'different units' => [3, 'conflict'],
        ];
    }

    #[DataProvider('submissions')]
    public function test_concurrent_workers_rely_on_the_unique_key(int $secondUnits, string $losingResult): void
    {
        $database = tempnam(sys_get_temp_dir(), 'usage_race_');
        $this->assertIsString($database);
        $workers = [];

        try {
            config([
                'database.default' => 'usage_race_setup',
                'database.connections.usage_race_setup' => [
                    'driver' => 'sqlite',
                    'database' => $database,
                    'foreign_key_constraints' => true,
                ],
            ]);
            $this->artisan('migrate', ['--database' => 'usage_race_setup'])->assertSuccessful();
            $subscription = UsageFixtures::create();
            $timestamp = Date::now('UTC')->format('Y-m-d\TH:i:s.uP');

            foreach ([2, $secondUnits] as $units) {
                $input = new InputStream;
                $worker = new Process([
                    PHP_BINARY, base_path('tests/Support/usage-race-worker.php'), $database,
                    (string) $subscription->merchant_id, (string) $subscription->customer_id,
                    $timestamp, (string) $units,
                ], base_path(), null, $input, 20);
                $workers[] = [$worker, $input];
                $worker->start();
            }

            foreach ($workers as [$worker]) {
                $this->assertTrue($worker->waitUntil(fn ($type, $output) => str_contains($output, 'ready')), $worker->getErrorOutput());
            }

            foreach ($workers as [, $input]) {
                $input->write("go\n");
                $input->close();
            }

            $statuses = [];
            foreach ($workers as [$worker]) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
                $lines = preg_split('/\R/', trim($worker->getOutput()));
                $result = json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame(1, $result['inserts'], 'Both workers must attempt the insert after observing the missing key.');
                $statuses[] = $result['status'];
            }

            $this->assertEqualsCanonicalizing(['created', $losingResult], $statuses);
            $this->assertDatabaseCount('usage_events', 1, 'usage_race_setup');
        } finally {
            foreach ($workers as [$worker, $input]) {
                $input->close();
                $worker->stop();
            }
            DB::purge('usage_race_setup');
            unlink($database);
        }
    }
}

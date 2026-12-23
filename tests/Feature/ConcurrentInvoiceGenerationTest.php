<?php

namespace Tests\Feature;

use App\Models\Invoice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\Support\UsageFixtures;
use Tests\TestCase;

class ConcurrentInvoiceGenerationTest extends TestCase
{
    public function test_competing_worker_cannot_publish_duplicate_lines_or_renew_twice(): void
    {
        $database = tempnam(sys_get_temp_dir(), 'invoice_race_');
        $this->assertIsString($database);
        $holder = null;
        $input = new InputStream;

        try {
            config([
                'database.default' => 'invoice_race_setup',
                'database.connections.invoice_race_setup' => [
                    'driver' => 'sqlite', 'database' => $database, 'foreign_key_constraints' => true,
                ],
            ]);
            $this->artisan('migrate', ['--database' => 'invoice_race_setup'])->assertSuccessful();
            $this->travelTo(CarbonImmutable::parse('2026-06-01T00:00:00Z'));
            $subscription = UsageFixtures::create();

            $worker = fn (string $mode, ?InputStream $stdin = null): Process => new Process([
                PHP_BINARY, base_path('tests/Support/invoice-race-worker.php'), $database,
                (string) $subscription->merchant_id, (string) $subscription->id, $mode,
            ], base_path(), null, $stdin, 20);

            $holder = $worker('hold', $input);
            $holder->start();
            $this->assertTrue($holder->waitUntil(fn ($type, $output) => str_contains($output, 'invoice sealed')),
                $holder->getErrorOutput().$holder->getOutput());

            $contender = $worker('contend')->mustRun();
            $this->assertSame(['status' => 'locked'], json_decode(trim($contender->getOutput()), true, flags: JSON_THROW_ON_ERROR));
            $this->assertDatabaseCount('invoices', 0, 'invoice_race_setup');
            $this->assertDatabaseCount('invoice_items', 0, 'invoice_race_setup');

            $input->write("commit\n");
            $input->close();
            $this->assertSame(0, $holder->wait(), $holder->getErrorOutput().$holder->getOutput());
            $invoice = Invoice::sole();

            $retry = $worker('retry')->mustRun();
            $this->assertSame(['invoice_id' => $invoice->id], json_decode(trim($retry->getOutput()), true, flags: JSON_THROW_ON_ERROR));
            $this->assertDatabaseCount('invoices', 1, 'invoice_race_setup');
            $this->assertDatabaseCount('invoice_items', 1, 'invoice_race_setup');
            $this->assertSame('2026-08-01', $subscription->refresh()->cycle_end_at->toDateString());
            $this->assertSame(2, $subscription->periods()->count());
        } finally {
            $input->close();
            $holder?->stop();
            DB::purge('invoice_race_setup');
            unlink($database);
        }
    }
}

<?php

namespace App\Jobs;

use App\Services\InvoiceService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

final class GenerateInvoiceJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 300;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $merchantId, public readonly int $subscriptionId) {}

    public function uniqueId(): string
    {
        return "{$this->merchantId}:{$this->subscriptionId}";
    }

    public function backoff(): array
    {
        return [60, 180, 300];
    }

    public function handle(InvoiceService $invoices): void
    {
        $invoices->generateDue($this->merchantId, $this->subscriptionId);
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Invoice generation failed.', [
            'merchant_id' => $this->merchantId,
            'subscription_id' => $this->subscriptionId,
            'exception_type' => $exception === null ? null : $exception::class,
        ]);
    }
}

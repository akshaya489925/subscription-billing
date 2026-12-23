<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

final class RollOverSubscriptions extends Command
{
    protected $signature = 'subscriptions:rollover';

    protected $description = 'Queue completed cycles for invoice generation and subsequent renewal';

    public function handle(): int
    {
        return $this->call('invoices:generate');
    }
}

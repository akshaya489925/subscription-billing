<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('invoices:generate')->everyMinute()->timezone('UTC')->onOneServer()->withoutOverlapping();
Schedule::command('usage:aggregate')->dailyAt('00:10')->timezone('UTC')->onOneServer()->withoutOverlapping();
Schedule::command('usage:aggregate --reconcile')->hourlyAt(40)->timezone('UTC')->onOneServer()->withoutOverlapping();

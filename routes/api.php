<?php

use App\Enums\TokenAbility;
use App\Http\Controllers\Api\UsageController;
use App\Http\Middleware\ThrottleUsageToken;
use Illuminate\Support\Facades\Route;

Route::post('/usage', [UsageController::class, 'store'])
    ->middleware(['merchant-api', 'abilities:'.TokenAbility::WriteUsage->value, ThrottleUsageToken::class])
    ->name('api.usage.store');

<?php

use App\Enums\UserRole;
use App\Http\Controllers\Auth\SessionController;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

Route::get('/', function () {
    return view('welcome');
});

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [SessionController::class, 'create'])->name('login');
    Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:login')->name('login.store');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [SessionController::class, 'destroy'])->name('logout');

    Route::middleware('user.active')->group(function (): void {
        Route::view('/dashboard', 'workspace', ['title' => 'Dashboard'])
            ->middleware('merchant.active')->name('dashboard');

        Route::view('/admin', 'workspace', ['title' => 'Super Admin'])
            ->middleware('role:'.UserRole::SuperAdmin->value)->name('admin.home');

        Route::get('/merchants/{merchant}/workspace', function (Request $request): View {
            $tenant = TenantContext::fromRequest($request);

            return view('workspace', ['title' => $tenant->merchantName, 'tenant' => $tenant]);
        })->whereNumber('merchant')->middleware('tenant')->name('merchants.workspace');
    });
});

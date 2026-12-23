<?php

use App\Enums\UserRole;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\Management\CustomerController;
use App\Http\Controllers\Management\DashboardController;
use App\Http\Controllers\Management\InvoiceController;
use App\Http\Controllers\Management\MerchantController;
use App\Http\Controllers\Management\PlanController;
use App\Http\Controllers\Management\SubscriptionController;
use App\Http\Controllers\Management\UsageEventController;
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

        Route::middleware('role:'.UserRole::SuperAdmin->value)->group(function (): void {
            Route::resource('merchants', MerchantController::class)->except(['show', 'destroy']);
            Route::patch('merchants/{merchant}/status', [MerchantController::class, 'changeStatus'])
                ->name('merchants.status');
        });

        Route::get('merchants/{merchant}', [MerchantController::class, 'show'])->name('merchants.show');

        Route::prefix('merchants/{merchant}')->name('merchants.')->scopeBindings()
            ->middleware('tenant')->group(function (): void {
                Route::get('workspace', function (Request $request): View {
                    $tenant = TenantContext::fromRequest($request);

                    return view('workspace', ['title' => $tenant->merchantName, 'tenant' => $tenant]);
                })->whereNumber('merchant')->name('workspace');

                Route::get('dashboard', DashboardController::class)->whereNumber('merchant')->name('dashboard');
                Route::resource('plans', PlanController::class)->except('destroy');
                Route::patch('plans/{plan}/status', [PlanController::class, 'changeStatus'])->name('plans.status');
                Route::resource('customers', CustomerController::class)->except('destroy');
                Route::patch('customers/{customer}/status', [CustomerController::class, 'changeStatus'])->name('customers.status');
                Route::resource('subscriptions', SubscriptionController::class)->only(['index', 'create', 'store', 'show']);
                Route::get('subscriptions/{subscription}/change-plan', [SubscriptionController::class, 'editPlan'])
                    ->name('subscriptions.plan.edit');
                Route::patch('subscriptions/{subscription}/change-plan', [SubscriptionController::class, 'updatePlan'])
                    ->name('subscriptions.plan.update');
                Route::patch('subscriptions/{subscription}/cancel', [SubscriptionController::class, 'cancel'])
                    ->name('subscriptions.cancel');
                Route::get('usage-events', [UsageEventController::class, 'index'])->name('usage-events.index');
                Route::get('invoices', [InvoiceController::class, 'index'])->name('invoices.index');
                Route::get('invoices/{invoice}', [InvoiceController::class, 'show'])->name('invoices.show');
                Route::get('invoices/{invoice}/print', [InvoiceController::class, 'printable'])->name('invoices.print');
                Route::post('subscriptions/{subscription}/invoices', [InvoiceController::class, 'generate'])
                    ->name('invoices.generate');
            });
    });
});

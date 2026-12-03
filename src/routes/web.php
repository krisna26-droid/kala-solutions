<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\CashAndAuditController;
use App\Http\Controllers\FolioController;
use App\Http\Controllers\HousekeepingController;
use App\Http\Controllers\ReservationController;
use App\Http\Middleware\SetTenantContext;
use Illuminate\Support\Facades\Route;

Route::get('/', static fn () => redirect()->route('calendar.index'));

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
});

Route::middleware(['auth', SetTenantContext::class])->group(function (): void {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    Route::get('/calendar', [CalendarController::class, 'index'])->name('calendar.index');

    Route::get('/reservations', [ReservationController::class, 'index'])->name('reservations.index');
    Route::post('/reservations', [ReservationController::class, 'store'])->name('reservations.store');
    Route::post('/reservations/{reservation}/check-in', [ReservationController::class, 'checkIn'])->name('reservations.check-in');
    Route::post('/reservations/{reservation}/check-out', [ReservationController::class, 'checkOut'])->name('reservations.check-out');

    Route::get('/folios/{folio}', [FolioController::class, 'show'])->name('folios.show');
    Route::post('/folios/{folio}/payments', [FolioController::class, 'recordPayment'])->name('folios.payments');
    Route::post('/folio-entries/{entry}/reverse', [FolioController::class, 'reverse'])->name('folios.reverse');

    Route::get('/cash-audit', [CashAndAuditController::class, 'index'])->name('cash-audit.index');
    Route::post('/cash-shifts/open', [CashAndAuditController::class, 'openShift'])->name('cash-shifts.open');
    Route::post('/cash-shifts/{shift}/close', [CashAndAuditController::class, 'closeShift'])->name('cash-shifts.close');
    Route::post('/night-audit/run', [CashAndAuditController::class, 'runNightAudit'])->name('night-audit.run');

    Route::get('/housekeeping', [HousekeepingController::class, 'index'])->name('housekeeping.index');
    Route::post('/housekeeping/rooms/{room}/status', [HousekeepingController::class, 'updateStatus'])->name('housekeeping.status');
});

Route::post('/locale', [\App\Http\Controllers\LocaleController::class, 'update'])->name('locale.update');

// Sprint 3C: Operations UI (Tape Chart M07b, Maintenance/OOO, Payment Links, Channel ARI) & Public Webhooks
Route::middleware(['auth'])->group(function () {
    Route::get('/tape-chart', [\App\Http\Controllers\TapeChartController::class, 'index'])->name('tape-chart.index');
    Route::post('/tape-chart/move', [\App\Http\Controllers\TapeChartController::class, 'move'])->name('tape-chart.move');
    Route::post('/operations/maintenance', [\App\Http\Controllers\OperationsHubController::class, 'storeTicket'])->name('operations.maintenance.store');
    Route::post('/operations/maintenance/{ticket}/resolve', [\App\Http\Controllers\OperationsHubController::class, 'resolveTicket'])->name('operations.maintenance.resolve');
    Route::post('/operations/payments', [\App\Http\Controllers\OperationsHubController::class, 'createPaymentLink'])->name('operations.payments.store');
    Route::post('/operations/channels/{connection}/push-ari', [\App\Http\Controllers\OperationsHubController::class, 'pushChannelAri'])->name('operations.channels.push-ari');
});

Route::post('/webhooks/payments/{provider}', \App\Http\Controllers\PaymentWebhookController::class)
    ->withoutMiddleware(['web'])
    ->name('webhooks.payments');

Route::get('/health/kala', \App\Http\Controllers\HealthCheckController::class)
    ->withoutMiddleware(['web'])
    ->name('health.kala');

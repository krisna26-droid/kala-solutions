<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

\Illuminate\Support\Facades\Schedule::call(function () {
    app(\App\Services\Compliance\GuestComplianceService::class)->purgeExpiredDocuments();
})->name('kala:purge-expired-documents')->dailyAt('02:00')->withoutOverlapping();

// Read-only drift check; a non-zero exit is logged as a warning by the command itself.
\Illuminate\Support\Facades\Schedule::command('kala:reconcile-inventory')
    ->name('kala:reconcile-inventory')
    ->dailyAt('03:30')
    ->withoutOverlapping();

// C9.2: before-arrival and after-stay guest emails; each goes once per booking.
\Illuminate\Support\Facades\Schedule::command('pms:send-guest-emails')
    ->name('pms:send-guest-emails')
    ->hourly()
    ->withoutOverlapping();

// C5.3: automatic night audit for properties that switched it on; it only closes the day that is due.
\Illuminate\Support\Facades\Schedule::command('pms:auto-night-audit')
    ->name('pms:auto-night-audit')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

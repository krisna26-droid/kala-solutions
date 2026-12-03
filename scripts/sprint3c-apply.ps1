$ErrorActionPreference = "Stop"

Write-Host "==> [1/4] Applying Kala Solutions Sprint 3C overlay (Inertia UI, Operations Hub & Payment Webhooks)..." -ForegroundColor Cyan
Copy-Item -Path ".\overlay\*" -Destination ".\src\" -Recurse -Force
Remove-Item -Recurse -Force .\overlay -ErrorAction SilentlyContinue

Write-Host "==> [2/4] Registering Sprint 3C routes in routes/web.php..." -ForegroundColor Cyan
@'
<?php
$path = '/var/www/html/routes/web.php';
$code = file_get_contents($path);

if (!str_contains($code, 'TapeChartController::class')) {
    $routes = <<<'PHP'

// Sprint 3C: Operations UI (Tape Chart M07b, Maintenance/OOO, Payment Links, Channel ARI) & Public Webhooks
Route::middleware(['auth'])->group(function () {
    Route::get('/tape-chart', [\App\Http\Controllers\TapeChartController::class, 'index'])->name('tape-chart.index');
    Route::post('/tape-chart/move', [\App\Http\Controllers\TapeChartController::class, 'move'])->name('tape-chart.move');
    Route::post('/operations/maintenance', [\App\Http\Controllers\OperationsHubController::class, 'storeTicket'])->name('operations.maintenance.store');
    Route::post('/operations/maintenance/{ticket}/resolve', [\App\Http\Controllers\OperationsHubController::class, 'resolveTicket'])->name('operations.maintenance.resolve');
    Route::post('/operations/payments', [\App\Http\Controllers\OperationsHubController::class, 'createPaymentLink'])->name('operations.payments.store');
    Route::post('/operations/channels/{connection}/push-ari', [\App\Http\Controllers\OperationsHubController::class, 'pushChannelAri'])->name('operations.channels.push-ari');
});

$csrfMiddleware = array_values(array_filter([
    \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
], 'class_exists'));

Route::post('/webhooks/payments/{provider}', \App\Http\Controllers\PaymentWebhookController::class)
    ->withoutMiddleware($csrfMiddleware)
    ->name('webhooks.payments');
PHP;

    file_put_contents($path, $code . $routes . "\n");
    echo "Registered Sprint 3C routes in routes/web.php.\n";
} else {
    echo "Sprint 3C routes already registered.\n";
}
'@ | docker compose exec -T app php

Write-Host "==> [3/4] Clearing route cache..." -ForegroundColor Cyan
docker compose exec -T app php artisan route:clear

Write-Host "==> [4/4] Running Sprint 3C Feature Tests (OperationsUiAndWebhookTest)..." -ForegroundColor Cyan
docker compose exec -T app php artisan test --filter="OperationsUiAndWebhookTest"

Write-Host "`nDONE! Sprint 3C (Inertia UI, Operations Hub & Public Payment Webhooks) is ready." -ForegroundColor Green

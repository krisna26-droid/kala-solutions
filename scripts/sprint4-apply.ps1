$ErrorActionPreference = "Stop"

Write-Host "==> [1/6] Applying Kala Solutions Sprint 4 overlay (Live Reverb Hook, Health Check & Production Infra)..." -ForegroundColor Cyan
Copy-Item -Path ".\overlay\*" -Destination ".\src\" -Recurse -Force
Copy-Item -Path ".\infra\*" -Destination ".\" -Recurse -Force
Remove-Item -Recurse -Force .\overlay, .\infra -ErrorAction SilentlyContinue

Write-Host "==> [2/6] Ensuring docker-compose.override.yml & .env.production are git-ignored..." -ForegroundColor Cyan
$gitignore = ".\.gitignore"
if (-not (Test-Path $gitignore)) { New-Item -ItemType File -Path $gitignore | Out-Null }
$giContent = Get-Content $gitignore -Raw
foreach ($entry in @("docker-compose.override.yml", ".env.production")) {
    if ($giContent -notmatch [regex]::Escape($entry)) {
        Add-Content -Path $gitignore -Value $entry
    }
}

Write-Host "==> [3/6] Wiring health check route, tenant_id prop, private Reverb channel, and UU PDP scheduler..." -ForegroundColor Cyan
@'
<?php
// 1. Expose tenant_id in TapeChartController::index() for Reverb private channel subscription
$tcPath = '/var/www/html/app/Http/Controllers/TapeChartController.php';
$tcCode = file_get_contents($tcPath);
if (!str_contains($tcCode, "'tenant_id' => \$property->tenant_id")) {
    $tcCode = str_replace(
        "'id' => \$property->id,",
        "'id' => \$property->id,\n                'tenant_id' => \$property->tenant_id,",
        $tcCode
    );
    file_put_contents($tcPath, $tcCode);
    echo "Added tenant_id to TapeChartController property prop.\n";
}

// 2. Register GET /health/kala (stateless, outside web middleware)
$webPath = '/var/www/html/routes/web.php';
$webCode = file_get_contents($webPath);
if (!str_contains($webCode, 'HealthCheckController::class')) {
    $webCode .= "\nRoute::get('/health/kala', \\App\\Http\\Controllers\\HealthCheckController::class)\n    ->withoutMiddleware(['web'])\n    ->name('health.kala');\n";
    file_put_contents($webPath, $webCode);
    echo "Registered GET /health/kala.\n";
}

// 3. Register fail-closed Reverb private channel in routes/channels.php
$channelsPath = '/var/www/html/routes/channels.php';
$channelsCode = file_exists($channelsPath) ? file_get_contents($channelsPath) : "<?php\n\nuse Illuminate\\Support\\Facades\\Broadcast;\n";
if (!str_contains($channelsCode, 'TapeChartChannelAuthorizer')) {
    $channelsCode .= "\nBroadcast::channel('tenant.{tenantId}.property.{propertyId}.tape-chart', \\App\\Broadcasting\\TapeChartChannelAuthorizer::class);\n";
    file_put_contents($channelsPath, $channelsCode);
    echo "Registered Reverb private channel in routes/channels.php.\n";
}

// 4. Register daily UU PDP auto-purge schedule in routes/console.php
$consolePath = '/var/www/html/routes/console.php';
$consoleCode = file_exists($consolePath) ? file_get_contents($consolePath) : "<?php\n";
if (!str_contains($consoleCode, 'kala:purge-expired-documents')) {
    $scheduleSnippet = <<<'PHP'

\Illuminate\Support\Facades\Schedule::call(function () {
    app(\App\Services\Compliance\GuestComplianceService::class)->purgeExpiredDocuments();
})->name('kala:purge-expired-documents')->dailyAt('02:00')->withoutOverlapping();
PHP;
    file_put_contents($consolePath, $consoleCode . $scheduleSnippet . "\n");
    echo "Registered daily UU PDP auto-purge schedule in routes/console.php.\n";
}
'@ | docker compose exec -T app php

Write-Host "==> [4/6] Clearing route cache & rebuilding Vite frontend assets..." -ForegroundColor Cyan
docker compose exec -T app php artisan route:clear
docker compose exec -T app npm run build

Write-Host "==> [5/6] Running Sprint 4 Feature Tests (ProductionReadinessAndRealtimeTest)..." -ForegroundColor Cyan
docker compose exec -T app php artisan test --filter="ProductionReadinessAndRealtimeTest"

Write-Host "==> [6/6] Verifying live /health/kala endpoint..." -ForegroundColor Cyan
curl.exe -s http://127.0.0.1:8080/health/kala
Write-Host "`n`nDONE! Sprint 4 (Live Reverb Hook, Health Check, Scheduler, Production Docker & CI) is ready." -ForegroundColor Green

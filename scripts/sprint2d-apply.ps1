$ErrorActionPreference = "Stop"

Write-Host "==> [1/3] Applying Kala Solutions Sprint 2D overlay (Bilingual EN/ID & Phase 2 Integration)..." -ForegroundColor Cyan
Copy-Item -Path ".\overlay\*" -Destination ".\src\" -Recurse -Force
Remove-Item -Recurse -Force .\overlay -ErrorAction SilentlyContinue

Write-Host "==> [2/3] Registering POST /locale route in routes/web.php..." -ForegroundColor Cyan
@'
<?php
$path = '/var/www/html/routes/web.php';
$code = file_get_contents($path);
if (!str_contains($code, "LocaleController::class")) {
    $routeLine = "\nRoute::post('/locale', [\\App\\Http\\Controllers\\LocaleController::class, 'update'])->name('locale.update');\n";
    file_put_contents($path, $code . $routeLine);
    echo "Registered POST /locale route.\n";
} else {
    echo "POST /locale route already registered.\n";
}
'@ | docker compose exec -T app php

Write-Host "==> [3/3] Running Sprint 2D Feature Tests (BilingualAndPhase2IntegrationTest)..." -ForegroundColor Cyan
docker compose exec -T app php artisan test --filter="BilingualAndPhase2IntegrationTest"

Write-Host "`nDONE! Sprint 2D (Bilingual ID/EN & Phase 2 Integration) is ready." -ForegroundColor Green

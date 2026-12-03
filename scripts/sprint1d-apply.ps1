$ErrorActionPreference = "Stop"

Write-Host "==> [1/5] Applying Kala Solutions Sprint 1D overlay..." -ForegroundColor Cyan
Copy-Item -Path "overlay\*" -Destination "src\" -Recurse -Force
Remove-Item -Recurse -Force overlay -ErrorAction SilentlyContinue

Write-Host "==> [2/5] Registering Inertia middleware..." -ForegroundColor Cyan
Get-Content "scripts\configure-sprint1d.php" -Raw | docker compose exec -T app php

Write-Host "==> [3/5] Running migrations & KalaPilotSeeder..." -ForegroundColor Cyan
docker compose exec -T app php artisan migrate --force
docker compose exec -T -e DB_DATABASE=kala_pms_test app php artisan migrate --force
docker compose exec -T app php artisan db:seed --class=KalaPilotSeeder --force

Write-Host "==> [4/5] Building Inertia + React + Tailwind production assets..." -ForegroundColor Cyan
docker compose exec -T app npm run build

Write-Host "==> [5/5] Running complete Phase 1 Vertical Slice test suite..." -ForegroundColor Cyan
docker compose exec -T app php artisan test --filter="TenantIsolationTest|ReservationConcurrencyTest|FolioAndNightAuditTest|FrontDeskAndHousekeepingTest"

Write-Host ""
Write-Host "DONE! Phase 1 Vertical Slice is LIVE at http://127.0.0.1:8080/login" -ForegroundColor Green
Write-Host "Demo Pilot Login: owner@kalapilot.test / Password123!" -ForegroundColor Yellow

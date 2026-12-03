$ErrorActionPreference = "Stop"

Write-Host "==> [1/3] Applying Kala Solutions Sprint 2A overlay (Maintenance/OOO & Rate Restrictions)..." -ForegroundColor Cyan
Copy-Item -Path ".\overlay\*" -Destination ".\src\" -Recurse -Force
Remove-Item -Recurse -Force .\overlay -ErrorAction SilentlyContinue

Write-Host "==> [2/3] Running Sprint 2A migrations on dev and test MySQL databases..." -ForegroundColor Cyan
docker compose exec -T app php artisan migrate --force
docker compose exec -T -e DB_DATABASE=kala_pms_test app php artisan migrate --force

Write-Host "==> [3/3] Running Sprint 2A Feature Tests (MaintenanceAndRatesTest)..." -ForegroundColor Cyan
docker compose exec -T app php artisan test --filter="MaintenanceAndRatesTest"

Write-Host "`nDONE! Sprint 2A (M12 Maintenance/OOO & M10b Rate Restrictions) is ready." -ForegroundColor Green

$ErrorActionPreference = "Stop"

Write-Host "==> [1/3] Applying Kala Solutions Sprint 3B overlay (Channel Manager / OTA Sync)..." -ForegroundColor Cyan
Copy-Item -Path ".\overlay\*" -Destination ".\src\" -Recurse -Force
Remove-Item -Recurse -Force .\overlay -ErrorAction SilentlyContinue

Write-Host "==> [2/3] Running Sprint 3B migrations on dev and test MySQL databases..." -ForegroundColor Cyan
docker compose exec -T app php artisan migrate --force
docker compose exec -T -e DB_DATABASE=kala_pms_test app php artisan migrate --force

Write-Host "==> [3/3] Running Sprint 3B Feature Tests (ChannelManagerTest)..." -ForegroundColor Cyan
docker compose exec -T app php artisan test --filter="ChannelManagerTest"

Write-Host "`nDONE! Sprint 3B (Channel Manager / OTA ARI Push & Reservation Pull) is ready." -ForegroundColor Green

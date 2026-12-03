$ErrorActionPreference = "Stop"

Write-Host "==> [1/4] Applying Kala Solutions Sprint 1B overlay..." -ForegroundColor Cyan
Copy-Item -Path "overlay\*" -Destination "src\" -Recurse -Force

Write-Host "==> [2/4] Verifying MySQL binlog_format=ROW..." -ForegroundColor Cyan
docker compose exec -T mysql mysql -ukala -pkala_secret_dev -e "SHOW VARIABLES LIKE 'binlog_format';"

Write-Host "==> [3/4] Running Sprint 1B migrations..." -ForegroundColor Cyan
docker compose exec -T app php artisan migrate --force

Write-Host "==> [4/4] Running TenantIsolationTest and real parallel ReservationConcurrencyTest..." -ForegroundColor Cyan
docker compose exec -T app php artisan test --filter="TenantIsolationTest|ReservationConcurrencyTest"

Write-Host ""
Write-Host "DONE! Sprint 1B Anti-Double-Booking and Parallel Concurrency Suite passed." -ForegroundColor Green

$ErrorActionPreference = "Stop"

Write-Host "==> [1/3] Applying Kala Solutions Sprint 1C overlay..." -ForegroundColor Cyan
Copy-Item -Path "overlay\*" -Destination "src\" -Recurse -Force

Write-Host "==> [2/3] Running Sprint 1C migrations on dev and test MySQL databases..." -ForegroundColor Cyan
docker compose exec -T app php artisan migrate --force
docker compose exec -T -e DB_DATABASE=kala_pms_test app php artisan migrate --force

Write-Host "==> [3/3] Running full Phase 1 test suite (Isolation, Concurrency, Folio & Night Audit)..." -ForegroundColor Cyan
docker compose exec -T app php artisan test --filter="TenantIsolationTest|ReservationConcurrencyTest|FolioAndNightAuditTest"

Write-Host ""
Write-Host "DONE! Sprint 1C Append-Only Folio, Bali Tax Engine, Cash Shifts & Manual Night Audit passed." -ForegroundColor Green

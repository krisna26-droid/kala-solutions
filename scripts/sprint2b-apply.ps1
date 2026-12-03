$ErrorActionPreference = "Stop"

Write-Host "==> [1/3] Applying Kala Solutions Sprint 2B overlay (APOA/CAKRAWASI, Encrypted Passports & PII Erasure)..." -ForegroundColor Cyan
Copy-Item -Path ".\overlay\*" -Destination ".\src\" -Recurse -Force
Remove-Item -Recurse -Force .\overlay -ErrorAction SilentlyContinue

Write-Host "==> [2/3] Running Sprint 2B migrations on dev and test MySQL databases..." -ForegroundColor Cyan
docker compose exec -T app php artisan migrate --force
docker compose exec -T -e DB_DATABASE=kala_pms_test app php artisan migrate --force

Write-Host "==> [3/3] Running Sprint 2B Feature Tests (ComplianceAndPiiTest)..." -ForegroundColor Cyan
docker compose exec -T app php artisan test --filter="ComplianceAndPiiTest"

Write-Host "`nDONE! Sprint 2B (M20 APOA/CAKRAWASI, Encrypted Documents & UU PDP/GDPR PII Erasure) is ready." -ForegroundColor Green

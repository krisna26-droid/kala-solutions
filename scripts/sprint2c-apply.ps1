$ErrorActionPreference = "Stop"

Write-Host "==> [1/2] Applying Kala Solutions Sprint 2C overlay (Virtualized Tape Chart M07b & Reverb Broadcast)..." -ForegroundColor Cyan
Copy-Item -Path ".\overlay\*" -Destination ".\src\" -Recurse -Force
Remove-Item -Recurse -Force .\overlay -ErrorAction SilentlyContinue

Write-Host "==> [2/2] Running Sprint 2C Feature Tests (TapeChartAndRealtimeTest)..." -ForegroundColor Cyan
docker compose exec -T app php artisan test --filter="TapeChartAndRealtimeTest"

Write-Host "`nDONE! Sprint 2C (M07b Virtualized Tape Chart & Real-Time Reverb Broadcast) is ready." -ForegroundColor Green

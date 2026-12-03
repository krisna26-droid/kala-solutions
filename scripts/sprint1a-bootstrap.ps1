$ErrorActionPreference = "Stop"

Write-Host "==> [1/6] Checking .env for Docker..." -ForegroundColor Cyan
if (-not (Test-Path ".env")) { Copy-Item ".env.docker.example" ".env" }
if (-not (Test-Path "src")) { New-Item -ItemType Directory -Path "src" | Out-Null }

Write-Host "==> [2/6] Building and starting Docker containers..." -ForegroundColor Cyan
docker compose up -d --build

Write-Host "==> [3/6] Installing fresh Laravel 13 inside container..." -ForegroundColor Cyan
if (-not (Test-Path "src\artisan")) {
    docker compose exec -T app sh -c "composer create-project laravel/laravel:^13.0 /tmp/kala_new --no-interaction && cp -a /tmp/kala_new/. /var/www/html/ && rm -rf /tmp/kala_new"
    docker compose exec -T app composer require inertiajs/inertia-laravel spatie/laravel-permission --no-interaction
    docker compose exec -T app npm install @inertiajs/react react react-dom @vitejs/plugin-react tailwindcss @tailwindcss/vite
}

Write-Host "==> [4/6] Applying Kala Solutions Sprint 1A overlay..." -ForegroundColor Cyan
Copy-Item -Path "overlay\*" -Destination "src\" -Recurse -Force

Write-Host "==> [5/6] Publishing Spatie config and configuring Laravel..." -ForegroundColor Cyan
docker compose exec -T app php artisan vendor:publish --provider="Spatie\Permission\PermissionServiceProvider" --tag="permission-migrations" --force
docker compose exec -T app php artisan vendor:publish --provider="Spatie\Permission\PermissionServiceProvider" --tag="permission-config" --force
Get-Content "scripts\configure-sprint1a.php" -Raw | docker compose exec -T app php

Write-Host "==> [6/6] Running migrations and TenantIsolationTest..." -ForegroundColor Cyan
docker compose exec -T app php artisan migrate --force
docker compose exec -T app php artisan test --filter=TenantIsolationTest

Write-Host ""
Write-Host "DONE! Kala Solutions Sprint 1A is running at http://127.0.0.1:8080" -ForegroundColor Green

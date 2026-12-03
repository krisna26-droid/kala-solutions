<?php
$envPath = '/var/www/html/.env';
$env = file_get_contents($envPath);
$replacements = [
    '/^APP_NAME=.*/m' => 'APP_NAME="Kala Solutions"',
    '/^DB_CONNECTION=.*/m' => 'DB_CONNECTION=mysql',
    '/^#?\s*DB_HOST=.*/m' => 'DB_HOST=mysql',
    '/^#?\s*DB_PORT=.*/m' => 'DB_PORT=3306',
    '/^#?\s*DB_DATABASE=.*/m' => 'DB_DATABASE=kala_pms',
    '/^#?\s*DB_USERNAME=.*/m' => 'DB_USERNAME=kala',
    '/^#?\s*DB_PASSWORD=.*/m' => 'DB_PASSWORD=kala_secret_dev',
    '/^CACHE_STORE=.*/m' => 'CACHE_STORE=redis',
    '/^QUEUE_CONNECTION=.*/m' => 'QUEUE_CONNECTION=redis',
    '/^REDIS_HOST=.*/m' => 'REDIS_HOST=redis',
];
foreach ($replacements as $pattern => $replacement) {
    $env = preg_replace($pattern, $replacement, $env);
}
if (!str_contains($env, 'BLIND_INDEX_MASTER_KEY=')) {
    $env .= "\nBLIND_INDEX_MASTER_KEY=" . bin2hex(random_bytes(32)) . "\n";
}
file_put_contents($envPath, $env);

$providersPath = '/var/www/html/bootstrap/providers.php';
$providers = file_get_contents($providersPath);
if (!str_contains($providers, 'TenancyServiceProvider')) {
    $providers = str_replace('];', "    App\\Providers\\TenancyServiceProvider::class,\n];", $providers);
    file_put_contents($providersPath, $providers);
}

$cfgPath = '/var/www/html/config/permission.php';
if (file_exists($cfgPath)) {
    $cfg = file_get_contents($cfgPath);
    $cfg = preg_replace("/'teams'\s*=>\s*false/", "'teams' => true", $cfg);
    $cfg = preg_replace("/'team_foreign_key'\s*=>\s*'[^']+'/", "'team_foreign_key' => 'tenant_id'", $cfg);
    file_put_contents($cfgPath, $cfg);
}
echo "Configured .env, TenancyServiceProvider, and Spatie Teams (tenant_id).\n";

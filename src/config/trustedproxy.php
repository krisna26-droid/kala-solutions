<?php

/*
|--------------------------------------------------------------------------
| Trusted reverse proxies
|--------------------------------------------------------------------------
|
| Only requests arriving from these addresses may set X-Forwarded-For/Host/Proto.
| Read by Illuminate\Http\Middleware\TrustProxies (do not call trustProxies() in
| bootstrap/app.php, which would override this).
|
| Default: loopback and private networks. They cannot be spoofed from the internet,
| and they cover both topologies used in production (Traefik on the Coolify network,
| or the host nginx proxying to the published 127.0.0.1 port via the Docker bridge).
| Narrow it per server, e.g. behind Coolify/Traefik:
|   TRUSTED_PROXIES=10.0.1.0/24,fd8a:e711:544::/64
|
| An empty value trusts no proxy. Never use "*": it trusts whoever calls the app.
|
*/

$proxies = env('TRUSTED_PROXIES', '127.0.0.1,::1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,fc00::/7');

return [
    'proxies' => array_values(array_filter(
        array_map('trim', explode(',', (string) $proxies)),
        static fn (string $proxy): bool => $proxy !== '' && $proxy !== '*' && $proxy !== '**',
    )),
];

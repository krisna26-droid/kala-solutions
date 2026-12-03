<?php

declare(strict_types=1);

namespace App\Providers;

use App\Security\BlindIndexService;
use App\Tenancy\TenantContext;
use Illuminate\Support\ServiceProvider;

class TenancyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TenantContext::class, static fn () => new TenantContext());

        $this->app->singleton(BlindIndexService::class, static function (): BlindIndexService {
            $key = (string) config('kala.blind_index_master_key', '');
            return new BlindIndexService($key);
        });
    }
}

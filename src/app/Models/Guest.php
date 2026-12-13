<?php

declare(strict_types=1);

namespace App\Models;

use App\Security\BlindIndexService;
use App\Tenancy\Concerns\BelongsToTenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Guest extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'uuid',
        'first_name',
        'last_name',
        'email',
        'phone',
        'doc_type',
        'issuing_country',
        'id_number_encrypted',
        'id_number_hash',
    ];

    protected $casts = [
        'id_number_encrypted' => 'encrypted',
        'is_vip' => 'boolean',
        'is_blacklisted' => 'boolean',
    ];

    protected $hidden = [
        'id_number_encrypted',
        'id_number_hash',
    ];

    protected static function booted(): void
    {
        static::creating(function (Guest $guest): void {
            if (empty($guest->uuid)) {
                $guest->uuid = (string) Str::uuid();
            }
        });

        static::saving(function (Guest $guest): void {
            if ($guest->id_number_encrypted && $guest->doc_type && $guest->issuing_country) {
                /** @var TenantContext $ctx */
                $ctx = app(TenantContext::class);
                $tenantUuid = $ctx->uuid();
                if ($tenantUuid !== null) {
                    $guest->id_number_hash = app(BlindIndexService::class)->hashGuestDocument(
                        $tenantUuid,
                        $guest->doc_type,
                        $guest->issuing_country,
                        (string) $guest->id_number_encrypted
                    );
                }
            }
        });
    }
}

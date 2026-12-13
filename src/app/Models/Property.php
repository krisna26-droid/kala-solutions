<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Property extends Model
{
    use BelongsToTenant;

    protected $attributes = [
        'timezone' => 'Asia/Makassar',
        'currency_code' => 'IDR',
        'night_audit_hour' => 2,
    ];

    protected $fillable = [
        'tenant_id',
        'uuid',
        'name',
        'legal_name',
        'address',
        'phone',
        'billing_email',
        'tax_id',
        'invoice_footer',
        'logo_path',
        'code',
        'timezone',
        'currency_code',
        'current_business_date',
        'night_audit_hour',
        'require_id_at_check_in',
        'prices_include_tax',
    ];

    protected $casts = [
        'current_business_date' => 'date',
        'night_audit_hour' => 'integer',
        'require_id_at_check_in' => 'boolean',
        'prices_include_tax' => 'boolean',
    ];

    /**
     * Property codes are public identifiers (booking URL, webhook URLs) and are
     * globally unique across tenants. Always stored trimmed and uppercase.
     */
    public static function normalizeCode(string $code): string
    {
        return strtoupper(trim($code));
    }

    /**
     * Resolve a property from a public URL segment, bypassing tenant scope.
     * Safe because codes are globally unique (see migration make_property_code_globally_unique).
     */
    public static function findByPublicCode(string $code): ?self
    {
        $normalized = static::normalizeCode($code);

        if ($normalized === '') {
            return null;
        }

        return static::withoutGlobalScopes()->where('code', $normalized)->first();
    }

    protected static function booted(): void
    {
        static::saving(function (Property $property): void {
            if (is_string($property->code)) {
                $property->code = static::normalizeCode($property->code);
            }
        });

        static::creating(function (Property $property): void {
            if (empty($property->uuid)) {
                $property->uuid = (string) Str::uuid();
            }
        });
    }

    public static function active(): ?self
    {
        $activeId = null;
        if (app()->bound('request') && request()->hasSession()) {
            $activeId = request()->session()->get('active_property_id');
        }

        if ($activeId) {
            $found = static::query()->where('id', (int) $activeId)->first();
            if ($found) {
                return $found;
            }
        }

        return static::query()->orderBy('id')->first();
    }

    public static function activeOrFail(): self
    {
        return static::active() ?? static::query()->orderBy('id')->firstOrFail();
    }
}

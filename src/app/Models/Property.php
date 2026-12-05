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
        'code',
        'timezone',
        'currency_code',
        'current_business_date',
        'night_audit_hour',
    ];

    protected $casts = [
        'current_business_date' => 'date',
        'night_audit_hour' => 'integer',
    ];

    protected static function booted(): void
    {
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

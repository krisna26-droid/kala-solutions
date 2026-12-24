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
        'check_in_time' => '14:00',
        'check_out_time' => '12:00',
        'children_allowed' => true,
        'pets_allowed' => false,
    ];

    /** Fields that make up the stay rules, in the order guests read them. */
    public const STAY_RULE_FIELDS = [
        'check_in_time',
        'check_out_time',
        'late_check_out_until',
        'late_check_out_fee_minor',
        'children_allowed',
        'pets_allowed',
        'house_rules',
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
        'check_in_time',
        'check_out_time',
        'late_check_out_until',
        'late_check_out_fee_minor',
        'children_allowed',
        'pets_allowed',
        'house_rules',
    ];

    protected $casts = [
        'current_business_date' => 'date',
        'night_audit_hour' => 'integer',
        'require_id_at_check_in' => 'boolean',
        'prices_include_tax' => 'boolean',
        'late_check_out_fee_minor' => 'integer',
        'children_allowed' => 'boolean',
        'pets_allowed' => 'boolean',
    ];

    /**
     * The stay rules as guests and staff see them.
     *
     * @return array{check_in_time: string, check_out_time: string, late_check_out_until: ?string, late_check_out_fee_minor: ?int, children_allowed: bool, pets_allowed: bool, house_rules: ?string}
     */
    public function stayRules(): array
    {
        return [
            'check_in_time' => (string) ($this->check_in_time ?? '14:00'),
            'check_out_time' => (string) ($this->check_out_time ?? '12:00'),
            'late_check_out_until' => $this->late_check_out_until,
            'late_check_out_fee_minor' => $this->late_check_out_fee_minor === null ? null : (int) $this->late_check_out_fee_minor,
            'children_allowed' => (bool) ($this->children_allowed ?? true),
            'pets_allowed' => (bool) ($this->pets_allowed ?? false),
            'house_rules' => $this->house_rules,
        ];
    }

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

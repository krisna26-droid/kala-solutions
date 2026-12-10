<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class TaxRule extends Model
{
    use BelongsToTenant;

    public const KIND_TAX = 'tax';

    public const KIND_SERVICE_CHARGE = 'service_charge';

    public const KINDS = [self::KIND_TAX, self::KIND_SERVICE_CHARGE];

    /** Folio entry type a rule's lines are posted as. */
    public static function inferKind(string $code): string
    {
        // Older rules and seeders marked the service charge only by an "SVC" code.
        return str_contains(strtolower($code), 'svc') ? self::KIND_SERVICE_CHARGE : self::KIND_TAX;
    }

    protected static function booted(): void
    {
        static::creating(function (TaxRule $rule): void {
            if (blank($rule->kind)) {
                $rule->kind = self::inferKind((string) $rule->code);
            }
        });
    }

    public function entryType(): string
    {
        return in_array($this->kind, self::KINDS, true) ? $this->kind : self::inferKind((string) $this->code);
    }

    /** Rate as a percentage for display: whole numbers as integers, otherwise two decimals. */
    public function ratePercent(): int|float
    {
        return $this->rate_bps % 100 === 0 ? intdiv($this->rate_bps, 100) : round($this->rate_bps / 100, 2);
    }

    protected $attributes = [
        'calculation_order' => 1,
        'is_compound' => false,
        'is_inclusive' => false,
        'is_active' => true,
    ];

    protected $fillable = [
        'tenant_id',
        'property_id',
        'code',
        'name',
        'kind',
        'rate_bps',
        'calculation_order',
        'is_compound',
        'is_inclusive',
        'is_active',
    ];

    protected $casts = [
        'rate_bps' => 'integer',
        'calculation_order' => 'integer',
        'is_compound' => 'boolean',
        'is_inclusive' => 'boolean',
        'is_active' => 'boolean',
    ];
}

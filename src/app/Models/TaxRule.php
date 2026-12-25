<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class TaxRule extends Model
{
    use BelongsToTenant;

    public const KIND_TAX = 'tax';

    public const KIND_SERVICE_CHARGE = 'service_charge';

    public const KINDS = [self::KIND_TAX, self::KIND_SERVICE_CHARGE];

    /** Room nights and room revenue such as a late check-out fee. */
    public const CATEGORY_ROOM = 'room';

    /** Booking sources the system sets itself, next to the ones staff pick (Reservation::SOURCE_OPTIONS). */
    public const SYSTEM_SOURCES = ['booking_engine', 'booking_com', 'agoda', 'expedia', 'airbnb', 'channex'];

    /** @return list<string> Kinds of charge a rule can apply to. */
    public static function categories(): array
    {
        return [self::CATEGORY_ROOM, ...CatalogItem::CATEGORIES];
    }

    /** @return list<string> Booking sources a rule can leave out. */
    public static function sources(): array
    {
        return array_values(array_unique([...Reservation::SOURCE_OPTIONS, ...self::SYSTEM_SOURCES]));
    }

    /**
     * The property's active rules that apply to one kind of charge, in calculation order. The
     * booking source only matters for room revenue: items are taxed the same whoever sold the stay.
     *
     * @return Collection<int, TaxRule>
     */
    public static function forCharge(int $propertyId, string $category, ?string $source = null): Collection
    {
        return self::withoutGlobalScopes()
            ->where('property_id', $propertyId)
            ->where('is_active', true)
            ->orderBy('calculation_order')
            ->orderBy('id')
            ->get()
            ->filter(fn (TaxRule $rule): bool => $rule->appliesTo($category, $source))
            ->values();
    }

    public function appliesTo(string $category, ?string $source = null): bool
    {
        $categories = $this->applies_to;
        if (is_array($categories) && ! in_array($category, $categories, true)) {
            return false;
        }

        return ! ($category === self::CATEGORY_ROOM
            && $source !== null
            && is_array($this->excluded_sources)
            && in_array($source, $this->excluded_sources, true));
    }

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
        'applies_to',
        'excluded_sources',
    ];

    protected $casts = [
        'rate_bps' => 'integer',
        'calculation_order' => 'integer',
        'is_compound' => 'boolean',
        'is_inclusive' => 'boolean',
        'is_active' => 'boolean',
        'applies_to' => 'array',
        'excluded_sources' => 'array',
    ];
}

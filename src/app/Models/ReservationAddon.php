<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Booking\AddonPricing;
use App\Services\Booking\InventoryHorizonService;
use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** C8.2c: an extra booked with a stay, with the name, counting rule and price it was sold at. */
class ReservationAddon extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'property_id',
        'reservation_id',
        'catalog_item_id',
        'code',
        'name',
        'pricing',
        'unit_price_minor',
        'guests',
        'apply_taxes',
    ];

    protected $casts = [
        'unit_price_minor' => 'integer',
        'guests' => 'integer',
        'apply_taxes' => 'boolean',
    ];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function catalogItem(): BelongsTo
    {
        return $this->belongsTo(CatalogItem::class);
    }

    /**
     * Extras booked with a stay, as staff and the guest see them, in the order they were booked.
     *
     * @return list<array<string, mixed>>
     */
    public static function summariesFor(Reservation $reservation): array
    {
        $stayDates = app(InventoryHorizonService::class)->expandNights($reservation->check_in_date, $reservation->check_out_date);

        return self::withoutGlobalScopes()
            ->where('reservation_id', $reservation->id)
            ->orderBy('id')
            ->get()
            ->map(fn (self $addon): array => $addon->summary($stayDates))
            ->values()
            ->all();
    }

    /** Idempotency key of the folio line Night Audit posts for this extra on a night. */
    public function postingKey(string $date): string
    {
        return "addon:{$this->id}:{$date}";
    }

    /** Folio line text for a night: "Breakfast × 2 (2026-12-10)". */
    public function postingDescription(int $quantity, string $date): string
    {
        return ($quantity > 1 ? "{$this->name} × {$quantity}" : $this->name) . " ({$date})";
    }

    /**
     * How many are sold on each night of the stay.
     *
     * @param  list<string>  $stayDates
     * @return array<string, int>
     */
    public function schedule(array $stayDates): array
    {
        return AddonPricing::schedule($this->pricing, (int) $this->guests, $stayDates);
    }

    /**
     * What staff and the guest see for this extra over the stay.
     *
     * @param  list<string>  $stayDates
     * @return array{id: int, code: string, name: string, pricing: string, unit_price_minor: int, guests: int, quantity: int, subtotal_minor: int, apply_taxes: bool}
     */
    public function summary(array $stayDates): array
    {
        $quantity = array_sum($this->schedule($stayDates));

        return [
            'id' => (int) $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'pricing' => $this->pricing,
            'unit_price_minor' => (int) $this->unit_price_minor,
            'guests' => (int) $this->guests,
            'quantity' => $quantity,
            'subtotal_minor' => (int) $this->unit_price_minor * $quantity,
            'apply_taxes' => (bool) $this->apply_taxes,
        ];
    }
}

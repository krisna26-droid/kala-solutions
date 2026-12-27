<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Folio extends Model
{
    use BelongsToTenant;

    protected $attributes = [
        'status' => 'open',
    ];

    protected $fillable = [
        'tenant_id',
        'property_id',
        'reservation_id',
        'house_account_id',
        'reservation_room_id',
        'folio_number',
        'currency_code',
        'status',
    ];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    /** Set on the folio of a house account; such a folio has no reservation. */
    public function houseAccount(): BelongsTo
    {
        return $this->belongsTo(HouseAccount::class);
    }

    public function isHouseAccount(): bool
    {
        return $this->house_account_id !== null;
    }

    public function reservationRoom(): BelongsTo
    {
        return $this->belongsTo(ReservationRoom::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(FolioEntry::class);
    }

    public function balanceMinor(): int
    {
        return (int) $this->entries()->sum('amount_minor');
    }
}

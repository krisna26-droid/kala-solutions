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
        'reservation_room_id',
        'folio_number',
        'currency_code',
        'status',
    ];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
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

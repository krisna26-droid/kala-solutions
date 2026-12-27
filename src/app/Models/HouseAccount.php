<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A running bill that belongs to no stay: sales to people who are not staying, complimentary
 * items, staff purchases. Its charges and payments live on its own folio.
 */
class HouseAccount extends Model
{
    use BelongsToTenant;

    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    protected $attributes = [
        'status' => self::STATUS_OPEN,
    ];

    protected $fillable = [
        'tenant_id',
        'property_id',
        'name',
        'notes',
        'status',
        'opened_by_user_id',
        'closed_at',
        'closed_by_user_id',
    ];

    protected $casts = [
        'closed_at' => 'datetime',
    ];

    public function folio(): HasOne
    {
        return $this->hasOne(Folio::class);
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }
}

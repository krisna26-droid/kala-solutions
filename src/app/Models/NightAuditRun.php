<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class NightAuditRun extends Model
{
    use BelongsToTenant;

    /**
     * Not stored: payment links of the run's no-show stays that the gateway would not close.
     *
     * @var list<string>
     */
    public array $openLinkReferences = [];

    protected $fillable = [
        'tenant_id',
        'property_id',
        'business_date',
        'run_by_user_id',
        'mode',
        'room_nights_posted',
        'no_shows_marked',
        'completed_at',
    ];

    protected $casts = [
        'business_date' => 'date',
        'room_nights_posted' => 'integer',
        'no_shows_marked' => 'integer',
        'completed_at' => 'datetime',
    ];
}

<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class CashShift extends Model
{
    use BelongsToTenant;

    protected $attributes = [
        'status' => 'open',
        'opening_cash_minor' => 0,
    ];

    protected $fillable = [
        'tenant_id',
        'property_id',
        'user_id',
        'business_date',
        'status',
        'opening_cash_minor',
        'expected_cash_minor',
        'actual_cash_minor',
        'variance_minor',
        'opened_at',
        'closed_at',
        'notes',
    ];

    protected $casts = [
        'business_date' => 'date',
        'opening_cash_minor' => 'integer',
        'expected_cash_minor' => 'integer',
        'actual_cash_minor' => 'integer',
        'variance_minor' => 'integer',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
    ];
}

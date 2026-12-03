<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = [
        'tenant_id',
        'actor_id',
        'impersonator_id',
        'action',
        'auditable_type',
        'auditable_id',
        'metadata',
    ];

    protected $casts = [
        'metadata' => 'array',
    ];
}

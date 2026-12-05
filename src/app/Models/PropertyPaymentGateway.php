<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PropertyPaymentGateway extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'property_id',
        'provider',
        'mode',
        'base_url',
        'secret_key_encrypted',
        'webhook_token_encrypted',
        'is_active',
    ];

    protected $hidden = [
        'secret_key_encrypted',
        'webhook_token_encrypted',
    ];

    protected $casts = [
        'secret_key_encrypted' => 'encrypted',
        'webhook_token_encrypted' => 'encrypted',
        'is_active' => 'boolean',
    ];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}

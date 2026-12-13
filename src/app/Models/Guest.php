<?php

declare(strict_types=1);

namespace App\Models;

use App\Security\BlindIndexService;
use App\Tenancy\Concerns\BelongsToTenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Guest extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'uuid',
        'first_name',
        'last_name',
        'email',
        'phone',
        'doc_type',
        'issuing_country',
        'id_number_encrypted',
        'id_number_hash',
    ];

    protected $casts = [
        'id_number_encrypted' => 'encrypted',
        'is_vip' => 'boolean',
        'is_blacklisted' => 'boolean',
    ];

    protected $hidden = [
        'id_number_encrypted',
        'id_number_hash',
    ];

    /**
     * Every word of the search must match a name, email or phone, so "Liam Connor" finds Liam Connor.
     * LIKE wildcards typed by staff are searched as characters; at most five words are used.
     */
    public function scopeMatching(Builder $query, string $search): Builder
    {
        foreach (array_slice(preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 5) as $term) {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
            $query->where(function (Builder $q) use ($like): void {
                $q->where('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('phone', 'like', $like);
            });
        }

        return $query;
    }

    /** Guests whose personal data was erased (UU PDP) are never offered or booked again. */
    public function scopeNotAnonymized(Builder $query): Builder
    {
        return $query->whereNull('anonymized_at')->where('first_name', '!=', 'ANONYMIZED');
    }

    protected static function booted(): void
    {
        static::creating(function (Guest $guest): void {
            if (empty($guest->uuid)) {
                $guest->uuid = (string) Str::uuid();
            }
        });

        static::saving(function (Guest $guest): void {
            if ($guest->id_number_encrypted && $guest->doc_type && $guest->issuing_country) {
                /** @var TenantContext $ctx */
                $ctx = app(TenantContext::class);
                $tenantUuid = $ctx->uuid();
                if ($tenantUuid !== null) {
                    $guest->id_number_hash = app(BlindIndexService::class)->hashGuestDocument(
                        $tenantUuid,
                        $guest->doc_type,
                        $guest->issuing_country,
                        (string) $guest->id_number_encrypted
                    );
                }
            }
        });
    }
}

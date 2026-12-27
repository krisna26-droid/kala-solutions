<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\AuditLog;
use App\Models\Folio;
use App\Models\HouseAccount;
use App\Models\Property;
use Illuminate\Support\Facades\DB;

/** Opens and closes house accounts; their charges and payments go through FolioService. */
final class HouseAccountService
{
    public function open(Property $property, string $name, ?string $notes, int $userId): HouseAccount
    {
        return DB::transaction(function () use ($property, $name, $notes, $userId): HouseAccount {
            $account = HouseAccount::create([
                'tenant_id' => $property->tenant_id,
                'property_id' => $property->id,
                'name' => $name,
                'notes' => $notes,
                'opened_by_user_id' => $userId,
            ]);

            Folio::create([
                'tenant_id' => $property->tenant_id,
                'property_id' => $property->id,
                'house_account_id' => $account->id,
                'folio_number' => 'FOL-HA-' . str_pad((string) $account->id, 4, '0', STR_PAD_LEFT),
                'currency_code' => $property->currency_code ?: 'IDR',
                'status' => 'open',
            ]);

            $this->audit($account, 'house_account.opened', $userId, ['notes' => $notes]);

            return $account;
        });
    }

    /** Closes a settled account: nothing owed and no credit left. Its folio then takes only reversals. */
    public function close(HouseAccount $account, int $userId): void
    {
        DB::transaction(function () use ($account, $userId): void {
            $account = HouseAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            if (! $account->isOpen()) {
                throw new \RuntimeException(__('errors.house_account_closed'));
            }
            $folio = Folio::query()->where('house_account_id', $account->id)->lockForUpdate()->firstOrFail();
            if ($folio->balanceMinor() !== 0) {
                throw new \RuntimeException(__('errors.house_account_not_settled'));
            }

            $folio->forceFill(['status' => 'closed'])->save();
            $account->forceFill(['status' => HouseAccount::STATUS_CLOSED, 'closed_at' => now(), 'closed_by_user_id' => $userId])->save();
            $this->audit($account, 'house_account.closed', $userId, []);
        });
    }

    /** @param array<string, mixed> $details */
    private function audit(HouseAccount $account, string $action, int $userId, array $details): void
    {
        AuditLog::create([
            'tenant_id' => $account->tenant_id,
            'actor_id' => $userId,
            'action' => $action,
            'auditable_type' => HouseAccount::class,
            'auditable_id' => $account->id,
            'metadata' => ['name' => $account->name] + $details,
        ]);
    }
}

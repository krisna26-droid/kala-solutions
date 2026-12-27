<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\InventoryReconciler;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Go-live of a property that was used for testing and demos: every operational record of that
 * property is removed and the business date starts on the go-live date. The setup (rooms, rates,
 * policies, taxes, catalog, staff, channels, gateways, photos) and the audit log are kept, and
 * other properties of the group are never touched. Guests are removed only when this property is
 * the only place they stayed.
 */
final class GoLiveReset
{
    public function __construct(
        private readonly InventoryReconciler $inventory,
        private readonly InventoryHorizonService $horizon,
        private readonly TenantContext $tenants,
    ) {}

    /**
     * What a go-live would remove, table by table.
     *
     * @return array<string, int>
     */
    public function counts(Property $property): array
    {
        $p = $property->id;
        $reservationIds = $this->reservationIds($property);

        return [
            'reservations' => $reservationIds->count(),
            'reservation_rooms' => DB::table('reservation_rooms')->where('property_id', $p)->count(),
            'room_nights' => DB::table('room_nights')->where('property_id', $p)->count(),
            'folios' => DB::table('folios')->where('property_id', $p)->count(),
            'house_accounts' => DB::table('house_accounts')->where('property_id', $p)->count(),
            'folio_entries' => DB::table('folio_entries')->where('property_id', $p)->count(),
            'payment_transactions' => DB::table('payment_transactions')->where('property_id', $p)->count(),
            'payment_refunds' => DB::table('payment_refunds')->where('property_id', $p)->count(),
            'invoices' => DB::table('invoices')->where('property_id', $p)->count(),
            'cash_shifts' => DB::table('cash_shifts')->where('property_id', $p)->count(),
            'night_audit_runs' => DB::table('night_audit_runs')->where('property_id', $p)->count(),
            'housekeeping_tasks' => DB::table('housekeeping_tasks')->where('property_id', $p)->count(),
            'maintenance_tickets' => DB::table('maintenance_tickets')->where('property_id', $p)->count(),
            'guest_documents' => DB::table('guest_documents')->where('property_id', $p)->count(),
            'apoa_reports' => DB::table('apoa_reports')->where('property_id', $p)->count(),
            'channel_sync_logs' => DB::table('channel_sync_logs')->where('property_id', $p)->count(),
            'guest_emails' => DB::table('guest_emails')->where('property_id', $p)->count(),
            'guests' => $this->guestsOnlyHere($property)->count(),
        ];
    }

    /**
     * Payment links still open at the gateway: removing them here does not cancel them there.
     *
     * @return list<string>
     */
    public function openPaymentLinks(Property $property): array
    {
        return DB::table('payment_transactions')
            ->where('property_id', $property->id)
            ->whereIn('status', ['pending', 'authorized'])
            ->orderBy('id')
            ->pluck('external_reference')
            ->map(fn ($ref): string => (string) $ref)
            ->all();
    }

    /**
     * Removes the operational data and starts the property on the go-live date.
     *
     * @return array<string, int> what was removed
     */
    public function reset(Property $property, CarbonImmutable $businessDate): array
    {
        $p = $property->id;
        $counts = $this->counts($property);
        $openLinks = $this->openPaymentLinks($property);
        $guestIds = $this->guestsOnlyHere($property)->all();
        $reservationIds = $this->reservationIds($property)->all();
        $files = DB::table('guest_documents')
            ->where(fn ($q) => $q->where('property_id', $p)->orWhereIn('guest_id', $guestIds))
            ->whereNotNull('storage_path')
            ->get(['storage_disk', 'storage_path']);

        DB::transaction(function () use ($p, $businessDate, $guestIds, $reservationIds): void {
            // Children before parents; self references of folio lines are cleared first.
            DB::table('payment_refunds')->where('property_id', $p)->delete();
            DB::table('payment_transactions')->where('property_id', $p)->delete();
            DB::table('invoices')->where('property_id', $p)->delete();
            DB::table('folio_entries')->where('property_id', $p)->update(['parent_entry_id' => null, 'reversed_entry_id' => null]);
            DB::table('folio_entries')->where('property_id', $p)->delete();
            DB::table('folios')->where('property_id', $p)->delete();
            // Trial house accounts go with their folios; the real ones are opened after go-live.
            DB::table('house_accounts')->where('property_id', $p)->delete();
            DB::table('night_audit_runs')->where('property_id', $p)->delete();
            DB::table('cash_shifts')->where('property_id', $p)->delete();
            DB::table('housekeeping_tasks')->where('property_id', $p)->delete();
            DB::table('room_nights')->where('property_id', $p)->delete();
            DB::table('maintenance_tickets')->where('property_id', $p)->delete();
            DB::table('reservation_room_rates')->where('property_id', $p)->delete();
            DB::table('reservation_addons')->where('property_id', $p)->delete();
            DB::table('guest_emails')->where('property_id', $p)->orWhereIn('guest_id', $guestIds)->delete();
            DB::table('reservation_guests')->whereIn('reservation_id', $reservationIds)->delete();
            DB::table('reservation_rooms')->where('property_id', $p)->delete();
            DB::table('reservations')->where('property_id', $p)->delete();
            DB::table('apoa_reports')->where('property_id', $p)->delete();
            DB::table('guest_documents')->where('property_id', $p)->orWhereIn('guest_id', $guestIds)->delete();
            DB::table('channel_sync_logs')->where('property_id', $p)->delete();
            DB::table('guests')->whereIn('id', $guestIds)->delete();

            DB::table('promo_codes')->where('property_id', $p)->update(['times_used' => 0]);
            DB::table('rooms')->where('property_id', $p)->update(['housekeeping_status' => 'clean']);
            DB::table('properties')->where('id', $p)->update(['current_business_date' => $businessDate->toDateString()]);
        });

        foreach ($files as $file) {
            Storage::disk($file->storage_disk ?: 'local')->delete($file->storage_path);
        }

        $fresh = $property->fresh();
        $tenant = Tenant::query()->findOrFail($fresh->tenant_id);
        $this->tenants->runAs($tenant, function () use ($fresh, $businessDate, $counts, $openLinks): void {
            // Nothing is sold or blocked any more, and the horizon starts on the go-live date.
            $this->inventory->repair($fresh);
            RoomType::withoutGlobalScopes()->where('property_id', $fresh->id)->get()
                ->each(fn (RoomType $type) => $this->horizon->ensureHorizon($type, $businessDate));

            AuditLog::create([
                'tenant_id' => $fresh->tenant_id,
                'actor_id' => null,
                'action' => 'property.go_live',
                'auditable_type' => Property::class,
                'auditable_id' => $fresh->id,
                'metadata' => [
                    'business_date' => $businessDate->toDateString(),
                    'deleted' => $counts,
                    'open_payment_links' => $openLinks,
                ],
            ]);
        });

        return $counts;
    }

    /** @return Collection<int, int> */
    private function reservationIds(Property $property): Collection
    {
        return DB::table('reservations')->where('property_id', $property->id)->pluck('id')->map(fn ($id): int => (int) $id);
    }

    /**
     * Guests whose every stay and document is at this property.
     *
     * @return Collection<int, int>
     */
    private function guestsOnlyHere(Property $property): Collection
    {
        $p = $property->id;
        $reservationIds = $this->reservationIds($property);

        $stayedHere = DB::table('reservations')->whereIn('id', $reservationIds)->pluck('primary_guest_id')
            ->merge(DB::table('reservation_guests')->whereIn('reservation_id', $reservationIds)->pluck('guest_id'))
            ->merge(DB::table('guest_documents')->where('property_id', $p)->pluck('guest_id'))
            ->map(fn ($id): int => (int) $id)
            ->unique();

        if ($stayedHere->isEmpty()) {
            return collect();
        }

        $elsewhere = DB::table('reservations')->where('property_id', '!=', $p)->whereIn('primary_guest_id', $stayedHere)->pluck('primary_guest_id')
            ->merge(DB::table('reservation_guests')
                ->join('reservations', 'reservations.id', '=', 'reservation_guests.reservation_id')
                ->where('reservations.property_id', '!=', $p)
                ->whereIn('reservation_guests.guest_id', $stayedHere)
                ->pluck('reservation_guests.guest_id'))
            ->merge(DB::table('guest_documents')->where('property_id', '!=', $p)->whereIn('guest_id', $stayedHere)->pluck('guest_id'))
            ->map(fn ($id): int => (int) $id)
            ->unique();

        return $stayedHere->diff($elsewhere)->values();
    }
}

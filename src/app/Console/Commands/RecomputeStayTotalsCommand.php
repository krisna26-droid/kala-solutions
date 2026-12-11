<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\ReservationRoomRate;
use App\Models\Tenant;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * One-off alignment after stay totals started carrying taxes and service (2026-12-11): open direct
 * stays saved before that still hold the room price alone, which their fees and deposits are taken
 * on. Reports by default; writes only with --apply, one audit entry per changed stay.
 */
class RecomputeStayTotalsCommand extends Command
{
    /** Sources that take the property's own terms; OTA bookings keep the channel's total. */
    private const DIRECT_SOURCES = ['direct', 'walk_in', 'phone', 'email', 'website', 'agent', 'corporate', 'booking_engine'];

    private const OPEN_STATUSES = ['confirmed', 'checked_in'];

    protected $signature = 'kala:recompute-stay-totals
        {--apply : Write the new totals (without it nothing is written)}
        {--property= : Only this property, by code or ID}';

    protected $description = 'Recompute the total (with taxes and service) of open direct stays from their locked nightly prices';

    public function handle(TenantContext $tenantContext, ReservationBookingService $bookings, InventoryHorizonService $horizon): int
    {
        $apply = (bool) $this->option('apply');
        $only = $this->option('property');

        $properties = Property::withoutGlobalScopes()
            ->when($only !== null && $only !== '', fn ($q) => ctype_digit((string) $only)
                ? $q->whereKey((int) $only)
                : $q->where('code', strtoupper(trim((string) $only))))
            ->orderBy('id')
            ->get();

        if ($only !== null && $only !== '' && $properties->isEmpty()) {
            $this->error("Property {$only} not found.");

            return self::FAILURE;
        }

        $changed = 0;
        $skipped = 0;

        foreach ($properties as $property) {
            $tenant = Tenant::query()->findOrFail($property->tenant_id);

            [$propertyChanged, $propertySkipped] = $tenantContext->runAs($tenant, function () use ($property, $bookings, $horizon, $apply): array {
                $changed = 0;
                $skipped = 0;

                $stays = Reservation::query()
                    ->where('property_id', $property->id)
                    ->whereIn('status', self::OPEN_STATUSES)
                    ->where(fn ($q) => $q->whereIn('source', self::DIRECT_SOURCES)->orWhereNull('source'))
                    ->orderBy('id')
                    ->get();

                foreach ($stays as $stay) {
                    if (! $this->hasEveryNightLocked($stay, $horizon)) {
                        $this->line("  {$stay->confirmation_code}: skipped (nightly prices were never locked)");
                        $skipped++;

                        continue;
                    }

                    $from = (int) $stay->estimated_total_minor;
                    $to = $bookings->stayTotal($stay);
                    if ($from === $to) {
                        continue;
                    }

                    $this->line("  {$stay->confirmation_code}: {$from} -> {$to}");
                    $changed++;

                    if ($apply) {
                        $stay->forceFill(['estimated_total_minor' => $to])->save();
                        AuditLog::create([
                            'tenant_id' => $stay->tenant_id,
                            'actor_id' => null,
                            'action' => 'reservation.total_recomputed',
                            'auditable_type' => Reservation::class,
                            'auditable_id' => $stay->id,
                            'metadata' => [
                                'confirmation_code' => $stay->confirmation_code,
                                'from' => $from,
                                'to' => $to,
                                'reason' => 'Stay totals include taxes and service (kala:recompute-stay-totals)',
                            ],
                        ]);
                    }
                }

                return [$changed, $skipped];
            });

            if ($propertyChanged > 0 || $propertySkipped > 0) {
                $this->info("Property {$property->id} ({$property->code}): {$propertyChanged} to update, {$propertySkipped} skipped");
            }
            $changed += $propertyChanged;
            $skipped += $propertySkipped;
        }

        $this->info(($apply ? 'Updated' : 'Would update') . " {$changed} stay total(s); {$skipped} skipped."
            . ($apply ? '' : ' (dry run, nothing written; add --apply to write)'));

        return self::SUCCESS;
    }

    /** Every night of every active room has a locked price; otherwise the total cannot be trusted. */
    private function hasEveryNightLocked(Reservation $stay, InventoryHorizonService $horizon): bool
    {
        $rooms = ReservationRoom::query()->where('reservation_id', $stay->id)->where('status', 'active')->get();
        if ($rooms->isEmpty()) {
            return false;
        }

        foreach ($rooms as $room) {
            $nights = count($horizon->expandNights(
                CarbonImmutable::parse($room->check_in_date),
                CarbonImmutable::parse($room->check_out_date),
            ));
            $locked = ReservationRoomRate::query()->where('reservation_room_id', $room->id)->count();
            if ($locked < $nights) {
                return false;
            }
        }

        return true;
    }
}

<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ReservationRoom;
use App\Models\RoomNight;
use App\Models\RoomTypeDailyInventory;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

class InventoryReconciliationCommand extends Command
{
    protected $signature = 'kala:reconcile-inventory';
    protected $description = 'Verify room_type_daily_inventory invariants (booked_count and ooo_rooms) across all tenants';

    public function handle(TenantContext $ctx): int
    {
        $drifts = 0;

        foreach (Tenant::query()->cursor() as $tenant) {
            $ctx->runAs($tenant, function () use ($tenant, &$drifts): void {
                $rows = RoomTypeDailyInventory::query()
                    ->where(function ($q): void {
                        $q->where('booked_count', '>', 0)->orWhere('ooo_rooms', '>', 0);
                    })
                    ->get();

                foreach ($rows as $inv) {
                    $dateStr = $inv->stay_date->toDateString();

                    $actualBooked = ReservationRoom::query()
                        ->where('property_id', $inv->property_id)
                        ->where('room_type_id', $inv->room_type_id)
                        ->where('status', 'active')
                        ->where('check_in_date', '<=', $dateStr)
                        ->where('check_out_date', '>', $dateStr)
                        ->count();

                    $actualOoo = RoomNight::query()
                        ->join('rooms', 'rooms.id', '=', 'room_nights.room_id')
                        ->where('room_nights.property_id', $inv->property_id)
                        ->where('rooms.room_type_id', $inv->room_type_id)
                        ->where('room_nights.stay_date', $dateStr)
                        ->where('room_nights.block_type', 'ooo')
                        ->count();

                    if ($inv->booked_count !== $actualBooked || $inv->ooo_rooms !== $actualOoo) {
                        $drifts++;
                        $this->error(sprintf(
                            '[DRIFT] tenant=%s prop=%d rt=%d date=%s booked(inv=%d,actual=%d) ooo(inv=%d,actual=%d)',
                            $tenant->slug,
                            $inv->property_id,
                            $inv->room_type_id,
                            $dateStr,
                            $inv->booked_count,
                            $actualBooked,
                            $inv->ooo_rooms,
                            $actualOoo
                        ));
                    }
                }
            });
        }

        if ($drifts > 0) {
            return self::FAILURE;
        }

        $this->info('Inventory invariants verified: 0 drifts found.');
        return self::SUCCESS;
    }
}

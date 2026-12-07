<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Property;
use App\Services\Booking\InventoryReconciler;
use Illuminate\Console\Command;

class RepairInventoryCommand extends Command
{
    protected $signature = 'kala:repair-inventory
        {--dry-run : Report what would change without writing}
        {--property= : Only repair this property ID}';

    protected $description = 'Recompute room_type_daily_inventory from reservations, OOO blocks and active rooms, and normalise legacy OTA reservation_rooms statuses';

    public function handle(InventoryReconciler $reconciler): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $totalDrift = 0;
        $totalLegacy = 0;

        $properties = Property::withoutGlobalScopes()
            ->when($this->option('property'), fn ($q, $id) => $q->whereKey((int) $id))
            ->orderBy('id')
            ->cursor();

        foreach ($properties as $property) {
            $result = $reconciler->repair($property, $dryRun);
            $totalDrift += count($result['drift']);
            $totalLegacy += $result['legacy_statuses'];

            if ($result['legacy_statuses'] === 0 && $result['drift'] === []) {
                continue;
            }

            $this->line("<info>Property {$property->id} ({$property->code})</info>: "
                . "{$result['legacy_statuses']} legacy reservation_rooms status(es), "
                . count($result['drift']) . ' inventory value(s)');

            foreach ($result['drift'] as $item) {
                $this->line(sprintf(
                    '  room_type=%d %s %s: %d -> %d',
                    $item['room_type_id'],
                    $item['stay_date'],
                    $item['field'],
                    $item['current'],
                    $item['expected']
                ));
            }
        }

        $verb = $dryRun ? 'Would fix' : 'Fixed';
        $this->info("{$verb} {$totalLegacy} legacy status(es) and {$totalDrift} inventory value(s)."
            . ($dryRun ? ' (dry run, nothing written)' : ''));

        return self::SUCCESS;
    }
}

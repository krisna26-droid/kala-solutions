<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Property;
use App\Services\Booking\InventoryReconciler;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class InventoryReconciliationCommand extends Command
{
    protected $signature = 'kala:reconcile-inventory {--property= : Only check this property ID}';

    protected $description = 'Report drift between room_type_daily_inventory and reservations / OOO blocks / active rooms (read-only)';

    public function handle(InventoryReconciler $reconciler): int
    {
        $drifts = 0;

        $properties = Property::withoutGlobalScopes()
            ->when($this->option('property'), fn ($q, $id) => $q->whereKey((int) $id))
            ->orderBy('id')
            ->cursor();

        foreach ($properties as $property) {
            foreach ($reconciler->findDrift($property) as $item) {
                $drifts++;
                $this->error(sprintf(
                    '[DRIFT] property=%d (%s) room_type=%d date=%s %s: inventory=%d expected=%d',
                    $property->id,
                    $property->code,
                    $item['room_type_id'],
                    $item['stay_date'],
                    $item['field'],
                    $item['current'],
                    $item['expected']
                ));
            }
        }

        if ($drifts > 0) {
            Log::warning('Inventory reconciliation found drift.', ['drifts' => $drifts]);
            $this->warn("{$drifts} drift(s) found. Run `php artisan kala:repair-inventory --dry-run` to review a fix.");

            return self::FAILURE;
        }

        $this->info('Inventory invariants verified: 0 drifts found.');

        return self::SUCCESS;
    }
}

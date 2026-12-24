<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Property;
use App\Services\Operations\GoLiveReset;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Starts a property for real use: removes the test and demo data and sets the first business date.
 * Without --execute it only reports. Executing asks for a backup first and the property code again.
 */
class GoLiveCommand extends Command
{
    protected $signature = 'pms:go-live
        {property : Code of the property going live}
        {--business-date= : First business date, Y-m-d}
        {--execute : Remove the data; without it nothing is changed}
        {--backup-taken : Confirms a database backup was taken just before}
        {--confirm= : The property code again, to confirm}';

    protected $description = 'Remove the test data of a property and start it on its go-live business date (dry run unless --execute)';

    public function handle(GoLiveReset $reset): int
    {
        $code = strtoupper(trim((string) $this->argument('property')));
        $property = Property::withoutGlobalScopes()->where('code', $code)->first();
        if ($property === null) {
            $this->error("No property with code {$code}.");

            return self::FAILURE;
        }

        $date = (string) $this->option('business-date');
        $businessDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $date) : false;
        if ($businessDate === false || $businessDate->format('Y-m-d') !== $date) {
            $this->error('Give the first business date as --business-date=YYYY-MM-DD.');

            return self::FAILURE;
        }

        $counts = $reset->counts($property);
        $openLinks = $reset->openPaymentLinks($property);
        $execute = (bool) $this->option('execute');

        $this->line(($execute ? 'Go-live' : 'Dry run') . " for {$property->name} ({$property->code}), business date {$property->current_business_date?->toDateString()} -> {$businessDate->toDateString()}");
        $this->line('Records that ' . ($execute ? 'will be' : 'would be') . ' removed:');
        foreach ($counts as $table => $count) {
            $this->line("  {$table}: {$count}");
        }
        $this->line('Kept: property settings, room types, rooms, rates, policies, taxes, catalog, promo codes (uses reset to 0), staff, channels, gateways, photos and the audit log.');
        if ($openLinks !== []) {
            $this->warn('Payment links still open at the gateway (cancel them in the gateway dashboard): ' . implode(', ', $openLinks));
        }

        if (! $execute) {
            $this->info('Nothing was changed. Run again with --execute --backup-taken --confirm=' . $property->code . ' to go live.');

            return self::SUCCESS;
        }

        if (! $this->option('backup-taken')) {
            $this->error('Take a database backup first, then add --backup-taken.');

            return self::FAILURE;
        }
        if (strtoupper(trim((string) $this->option('confirm'))) !== $property->code) {
            $this->error("To confirm, repeat the property code: --confirm={$property->code}");

            return self::FAILURE;
        }

        $reset->reset($property, $businessDate);
        $this->info("Go-live done: {$property->code} starts on business date {$businessDate->toDateString()}.");

        return self::SUCCESS;
    }
}

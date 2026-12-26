<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\Property;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * C5.3: runs the night audit of every property that switched it on, at its night audit hour.
 *
 * A business day D closes at the night audit hour H: on the next calendar day for an early-morning
 * hour (H before noon), or on D itself for an evening hour. Only the day that is due is closed; a
 * property further behind is reported and left for staff, so a long outage never posts several
 * days of charges unattended.
 */
final class AutoNightAudit
{
    public function __construct(
        private readonly ManualNightAuditService $audit,
        private readonly TenantContext $tenants,
    ) {}

    /** @return list<array{property: string, result: string, business_date: string}> */
    public function run(): array
    {
        $results = [];

        $properties = Property::withoutGlobalScopes()->where('auto_night_audit', true)->orderBy('id')->get();
        foreach ($properties as $property) {
            $tenant = Tenant::query()->whereKey($property->tenant_id)->where('status', 'active')->first();
            if ($tenant === null) {
                continue;
            }

            $businessDate = $property->current_business_date->toDateString();
            $due = self::dueBusinessDate($property);

            if ($businessDate > $due) {
                continue;
            }

            if ($businessDate < $due) {
                Log::warning('Automatic night audit skipped: the property is more than one day behind', [
                    'property' => $property->code,
                    'business_date' => $businessDate,
                    'due' => $due,
                ]);
                $results[] = ['property' => $property->code, 'result' => 'behind', 'business_date' => $businessDate];

                continue;
            }

            try {
                $this->tenants->runAs($tenant, fn () => $this->audit->run($property, null, $businessDate, 'auto'));
                $results[] = ['property' => $property->code, 'result' => 'audited', 'business_date' => $businessDate];
            } catch (DeparturesPendingException $e) {
                // Staff check those guests out and close the day by hand.
                Log::warning('Automatic night audit skipped: guests due to leave are still checked in', [
                    'property' => $property->code,
                    'business_date' => $businessDate,
                    'reservations' => $e->confirmationCodes,
                ]);
                $results[] = ['property' => $property->code, 'result' => 'departures_pending', 'business_date' => $businessDate];
            } catch (\Throwable $e) {
                Log::warning('Automatic night audit failed', ['property' => $property->code, 'error' => $e->getMessage()]);
                $results[] = ['property' => $property->code, 'result' => 'failed: ' . $e->getMessage(), 'business_date' => $businessDate];
            }
        }

        return $results;
    }

    /** The latest business day whose night audit hour has passed, in the property's own time. */
    public static function dueBusinessDate(Property $property, ?CarbonImmutable $now = null): string
    {
        $hour = max(0, min(23, (int) ($property->night_audit_hour ?? 2)));
        $local = ($now ?? CarbonImmutable::now())->setTimezone($property->timezone ?: 'Asia/Makassar');
        $day = $local->subHours($hour)->startOfDay();

        return ($hour < 12 ? $day->subDay() : $day)->toDateString();
    }
}

<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\BookingConflictException;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Tenant;
use App\Services\Booking\ReservationBookingService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class TestBookWorkerCommand extends Command
{
    protected $signature = 'kala:test-book-worker
        {--tenant= : Tenant ID}
        {--property= : Property ID}
        {--guest= : Guest ID}
        {--room-type= : Room Type ID}
        {--room= : Optional Physical Room ID}
        {--check-in= : YYYY-MM-DD}
        {--check-out= : YYYY-MM-DD}
        {--start-at= : Unix timestamp with microseconds to synchronize launch}';

    protected $description = 'Internal worker used by parallel concurrency tests to contend on real InnoDB locks';

    public function handle(TenantContext $ctx, ReservationBookingService $booking): int
    {
        $startAt = (float) $this->option('start-at');
        if ($startAt > 0) {
            $waitMicros = (int) (($startAt - microtime(true)) * 1_000_000);
            if ($waitMicros > 0 && $waitMicros < 5_000_000) {
                usleep($waitMicros);
            }
        }

        $tenant = Tenant::query()->findOrFail((int) $this->option('tenant'));

        return $ctx->runAs($tenant, function () use ($booking): int {
            $property = Property::query()->findOrFail((int) $this->option('property'));
            $guest = Guest::query()->findOrFail((int) $this->option('guest'));
            $roomOpt = $this->option('room');

            $req = ['room_type_id' => (int) $this->option('room-type')];
            if ($roomOpt !== null && $roomOpt !== '') {
                $req['room_id'] = (int) $roomOpt;
            }

            try {
                $res = $booking->createReservation(
                    $property,
                    $guest,
                    CarbonImmutable::parse((string) $this->option('check-in')),
                    CarbonImmutable::parse((string) $this->option('check-out')),
                    [$req]
                );
                $this->line('OK:' . $res->confirmation_code);
                return 0;
            } catch (BookingConflictException $e) {
                $this->line('CONFLICT:' . $e->getMessage());
                return 49; // Custom code representing HTTP 409 Conflict
            }
        });
    }
}

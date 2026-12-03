<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\TaxRule;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Operations\FrontDeskService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class KalaPilotSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::query()->firstOrCreate(
            ['slug' => 'kala-pilot-sanur'],
            ['name' => 'Kala Pilot Villa Group', 'status' => 'active', 'solo_owner_mode' => true]
        );

        $owner = User::query()->firstOrCreate(
            ['email' => 'owner@kalapilot.test'],
            [
                'tenant_id' => $tenant->id,
                'name' => 'Pilot Owner',
                'password' => Hash::make('Password123!'),
            ]
        );

        /** @var TenantContext $ctx */
        $ctx = app(TenantContext::class);

        $ctx->runAs($tenant, function () use ($owner): void {
            $property = Property::query()->firstOrCreate(
                ['code' => 'PSV'],
                [
                    'name' => 'Puri Sanur Pilot Villa',
                    'timezone' => 'Asia/Makassar',
                    'currency_code' => 'IDR',
                    'current_business_date' => '2026-12-03',
                    'night_audit_hour' => 2,
                ]
            );

            TaxRule::query()->firstOrCreate(
                ['property_id' => $property->id, 'code' => 'SVC'],
                ['name' => 'Service Charge 10%', 'rate_bps' => 1000, 'calculation_order' => 1, 'is_compound' => false, 'is_inclusive' => false]
            );
            TaxRule::query()->firstOrCreate(
                ['property_id' => $property->id, 'code' => 'PB1'],
                ['name' => 'PB1 Local Tax 10%', 'rate_bps' => 1000, 'calculation_order' => 2, 'is_compound' => true, 'is_inclusive' => false]
            );

            $dlx = RoomType::query()->firstOrCreate(
                ['property_id' => $property->id, 'code' => 'DLX'],
                ['name' => 'Deluxe Garden', 'max_occupancy' => 2, 'base_rate_minor' => 1_500_000, 'currency_code' => 'IDR']
            );
            $vla = RoomType::query()->firstOrCreate(
                ['property_id' => $property->id, 'code' => 'VLA'],
                ['name' => 'One-Bedroom Pool Villa', 'max_occupancy' => 2, 'base_rate_minor' => 2_800_000, 'currency_code' => 'IDR']
            );

            $rooms = [];
            foreach (['101', '102', '103', '104'] as $num) {
                $rooms[$num] = Room::query()->firstOrCreate(
                    ['property_id' => $property->id, 'room_number' => $num],
                    ['room_type_id' => $dlx->id, 'floor' => '1', 'housekeeping_status' => 'clean']
                );
            }
            foreach (['V01', 'V02'] as $num) {
                $rooms[$num] = Room::query()->firstOrCreate(
                    ['property_id' => $property->id, 'room_number' => $num],
                    ['room_type_id' => $vla->id, 'floor' => 'Villa', 'housekeeping_status' => 'clean']
                );
            }

            $inv = app(InventoryHorizonService::class);
            $inv->generateHorizonForRoomType($dlx, CarbonImmutable::parse('2026-12-03'), 18);
            $inv->generateHorizonForRoomType($vla, CarbonImmutable::parse('2026-12-03'), 18);

            if (Reservation::query()->where('property_id', $property->id)->count() === 0) {
                $booking = app(ReservationBookingService::class);
                $frontDesk = app(FrontDeskService::class);

                $g1 = Guest::create([
                    'first_name' => 'Lukas',
                    'last_name' => 'Weber',
                    'email' => 'lukas.weber@example.de',
                    'doc_type' => 'PASSPORT',
                    'issuing_country' => 'DE',
                    'id_number_encrypted' => 'C01X00T47',
                ]);
                $res1 = $booking->createReservation(
                    $property,
                    $g1,
                    CarbonImmutable::parse('2026-12-03'),
                    CarbonImmutable::parse('2026-12-06'),
                    [['room_type_id' => $vla->id, 'room_id' => $rooms['V01']->id]]
                );
                $frontDesk->checkIn($res1, $owner->id);

                $g2 = Guest::create([
                    'first_name' => 'Putu',
                    'last_name' => 'Mahendra',
                    'email' => 'putu.mahendra@example.id',
                    'doc_type' => 'KTP',
                    'issuing_country' => 'ID',
                    'id_number_encrypted' => '5103020101900001',
                ]);
                $booking->createReservation(
                    $property,
                    $g2,
                    CarbonImmutable::parse('2026-12-04'),
                    CarbonImmutable::parse('2026-12-07'),
                    [['room_type_id' => $dlx->id, 'room_id' => $rooms['101']->id]]
                );
            }
        });
    }
}

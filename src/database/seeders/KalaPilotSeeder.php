<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\CashShift;
use App\Models\ChannelConnection;
use App\Models\ChannelSyncLog;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\HousekeepingTask;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\TaxRule;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Finance\FolioService;
use App\Services\Operations\FrontDeskService;
use App\Services\Payments\PaymentGatewayService;
use App\Services\Security\RbacSetupService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;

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
                'name' => 'Pilot Owner',
                'password' => Hash::make('Password123!'),
            ]
        );

        // tenant_id is not mass assignable on User, so set it explicitly.
        if ((int) $owner->tenant_id !== (int) $tenant->id) {
            $owner->forceFill(['tenant_id' => $tenant->id])->save();
        }

        // RBAC is fail-closed: the pilot owner needs an explicit role.
        RbacSetupService::sync();
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($tenant->id);
        if (! $owner->hasRole('owner')) {
            $owner->assignRole('owner');
        }
        $registrar->setPermissionsTeamId(null);

        /** @var TenantContext $ctx */
        $ctx = app(TenantContext::class);

        $ctx->runAs($tenant, function () use ($owner, $tenant): void {
            $property = Property::query()->firstOrCreate(
                ['code' => 'PSV'],
                [
                    'name' => 'Puri Sanur Pilot Villa',
                    'timezone' => 'Asia/Makassar',
                    'currency_code' => 'IDR',
                    'current_business_date' => '2026-12-04',
                    'night_audit_hour' => 2,
                ]
            );

            $businessDate = CarbonImmutable::parse($property->current_business_date?->toDateString() ?? '2026-12-04');

            // 1. Tax Rules (Service Charge 10% + PB1 10% Compound)
            TaxRule::query()->firstOrCreate(
                ['property_id' => $property->id, 'code' => 'SVC'],
                ['name' => 'Service Charge 10%', 'rate_bps' => 1000, 'calculation_order' => 1, 'is_compound' => false, 'is_inclusive' => false]
            );
            TaxRule::query()->firstOrCreate(
                ['property_id' => $property->id, 'code' => 'PB1'],
                ['name' => 'PB1 Local Tax 10%', 'rate_bps' => 1000, 'calculation_order' => 2, 'is_compound' => true, 'is_inclusive' => false]
            );

            // 2. Room Types (3 Types)
            $dlx = RoomType::query()->firstOrCreate(
                ['property_id' => $property->id, 'code' => 'DLX'],
                ['name' => 'Deluxe Garden', 'max_occupancy' => 2, 'base_rate_minor' => 1_500_000, 'currency_code' => 'IDR']
            );
            $ste = RoomType::query()->firstOrCreate(
                ['property_id' => $property->id, 'code' => 'STE'],
                ['name' => 'Premier Terrace Suite', 'max_occupancy' => 3, 'base_rate_minor' => 2_200_000, 'currency_code' => 'IDR']
            );
            $vla = RoomType::query()->firstOrCreate(
                ['property_id' => $property->id, 'code' => 'VLA'],
                ['name' => 'One-Bedroom Pool Villa', 'max_occupancy' => 2, 'base_rate_minor' => 2_800_000, 'currency_code' => 'IDR']
            );

            // 3. Rooms (12 Rooms)
            $roomSpecs = [
                ['101', $dlx->id, '1', 'inspected'],
                ['102', $dlx->id, '1', 'dirty'],
                ['103', $dlx->id, '1', 'dirty'],
                ['104', $dlx->id, '1', 'clean'],
                ['105', $dlx->id, '1', 'inspected'],
                ['201', $ste->id, '2', 'clean'],
                ['202', $ste->id, '2', 'inspected'],
                ['203', $ste->id, '2', 'clean'],
                ['204', $ste->id, '2', 'out_of_order'],
                ['V01', $vla->id, 'Villa', 'clean'],
                ['V02', $vla->id, 'Villa', 'dirty'],
                ['V03', $vla->id, 'Villa', 'inspected'],
            ];

            $rooms = [];
            foreach ($roomSpecs as [$num, $typeId, $floor]) {
                $rooms[$num] = Room::query()->firstOrCreate(
                    ['property_id' => $property->id, 'room_number' => $num],
                    ['room_type_id' => $typeId, 'floor' => $floor, 'housekeeping_status' => 'clean', 'is_active' => true]
                );
            }

            // Generate 30-day inventory horizon covering past, today, and upcoming dates
            $inv = app(InventoryHorizonService::class);
            $horizonStart = $businessDate->subDays(4);
            foreach ([$dlx, $ste, $vla] as $rt) {
                $inv->generateHorizonForRoomType($rt, $horizonStart, 30);
            }

            // 4. Rate Plans (10 Rate Plans)
            $ratePlanSpecs = [
                [$dlx->id, 'DLX-BAR', 'Deluxe Best Available Rate', 'RO', 1_500_000, 2, 350_000],
                [$dlx->id, 'DLX-BB', 'Deluxe Bed & Breakfast', 'BB', 1_750_000, 2, 400_000],
                [$dlx->id, 'DLX-OTA', 'Deluxe OTA Nett Rate', 'BB', 1_450_000, 2, 350_000],
                [$dlx->id, 'DLX-LONG', 'Deluxe Stay 4+ Nights', 'BB', 1_350_000, 2, 300_000],
                [$ste->id, 'STE-BAR', 'Suite Best Available Rate', 'RO', 2_200_000, 2, 450_000],
                [$ste->id, 'STE-BB', 'Suite Breakfast Included', 'BB', 2_450_000, 2, 450_000],
                [$ste->id, 'STE-CORP', 'Suite Corporate Contract', 'BB', 2_050_000, 2, 400_000],
                [$vla->id, 'VLA-BAR', 'Pool Villa Best Available', 'BB', 2_800_000, 2, 550_000],
                [$vla->id, 'VLA-HNY', 'Pool Villa Honeymoon Package', 'HB', 3_400_000, 2, 600_000],
                [$vla->id, 'VLA-OTA', 'Pool Villa OTA Distribution', 'BB', 2_650_000, 2, 550_000],
            ];

            foreach ($ratePlanSpecs as [$rtId, $code, $name, $meal, $rate, $occ, $extra]) {
                RatePlan::query()->firstOrCreate(
                    ['tenant_id' => $tenant->id, 'property_id' => $property->id, 'code' => $code],
                    [
                        'room_type_id' => $rtId,
                        'name' => $name,
                        'meal_plan' => $meal,
                        'base_rate_minor' => $rate,
                        'base_occupancy' => $occ,
                        'extra_person_rate_minor' => $extra,
                        'is_active' => true,
                    ]
                );
            }

            // 5. Guests (12 Realistic WNI & WNA Guests for Front Desk + APOA Compliance)
            $guestSpecs = [
                ['Lukas', 'Weber', 'lukas.weber@example.de', '+49 170 441290', 'PASSPORT', 'DE', 'C01X00T47', 'DE', 'VOA', 'DPS'],
                ['Putu', 'Mahendra', 'putu.mahendra@example.id', '+62 812 3901 4412', 'KTP', 'ID', '5103020101900001', 'ID', null, null],
                ['Chloe', 'Martin', 'chloe.martin@example.fr', '+33 6 44 19 88 21', 'PASSPORT', 'FR', '19FA77201', 'FR', 'VOA', 'DPS'],
                ['Kenji', 'Takahashi', 'kenji.takahashi@example.jp', '+81 90 3321 7740', 'PASSPORT', 'JP', 'TK8842109', 'JP', 'VOA', 'DPS'],
                ['Sarah', 'Mitchell', 'sarah.mitchell@example.au', '+61 412 882 910', 'PASSPORT', 'AU', 'PA9941208', 'AU', 'VOA', 'DPS'],
                ['Budi', 'Santoso', 'budi.santoso@example.id', '+62 811 2208 9931', 'KTP', 'ID', '3174011205880004', 'ID', null, null],
                ['Oliver', 'Bennett', 'oliver.bennett@example.co.uk', '+44 7700 900412', 'PASSPORT', 'GB', '548201944', 'GB', 'B211A', 'DPS'],
                ['Nadia', 'Pratiwi', 'nadia.pratiwi@example.id', '+62 813 5510 2290', 'KTP', 'ID', '5171024809940002', 'ID', null, null],
                ['Hendrik', 'van Dijk', 'hendrik.vandijk@example.nl', '+31 6 2291 0481', 'PASSPORT', 'NL', 'NWK442910', 'NL', 'VOA', 'DPS'],
                ['Mei Lin', 'Tan', 'meilin.tan@example.sg', '+65 9124 8830', 'PASSPORT', 'SG', 'K8821044B', 'SG', 'VISA_FREE', 'DPS'],
                ['Daniel', 'Carter', 'daniel.carter@example.com', '+1 415 882 1903', 'PASSPORT', 'US', '610492817', 'US', 'VOA', 'CGK'],
                ['Ayu', 'Lestari', 'ayu.lestari@example.id', '+62 819 3611 7024', 'KTP', 'ID', '5104035211920003', 'ID', null, null],
            ];

            $guests = [];
            foreach ($guestSpecs as $i => [$fn, $ln, $email, $phone, $docType, $country, $docNum, $nat, $visa, $port]) {
                $guests[$i] = Guest::query()->firstOrCreate(
                    ['email' => $email],
                    [
                        'first_name' => $fn,
                        'last_name' => $ln,
                        'phone' => $phone,
                        'doc_type' => $docType,
                        'issuing_country' => $country,
                        'id_number_encrypted' => $docNum,
                        'nationality_code' => $nat,
                        'passport_number_encrypted' => $docType === 'PASSPORT' ? $docNum : null,
                        'visa_type' => $visa,
                        'arrival_port' => $port,
                    ]
                );
                $guests[$i]->forceFill([
                    'nationality_code' => $nat,
                    'visa_type' => $visa,
                    'arrival_port' => $port,
                    'arrival_date_indonesia' => $docType === 'PASSPORT' ? $businessDate->subDays(($i % 3) + 1)->toDateString() : null,
                ])->save();
            }

            // 6. Reservations (Ensure 12+ Reservations across In-House, Arrivals, Departures, Upcoming, Cancelled)
            $booking = app(ReservationBookingService::class);
            $frontDesk = app(FrontDeskService::class);
            $folioService = app(FolioService::class);
            $paymentGateway = app(PaymentGatewayService::class);

            $resPlans = [
                // [guestIdx, roomNum, roomTypeId, offsetIn, offsetOut, targetStatus, source, addonDesc, addonMinor]
                [2, '102', $dlx->id, -2, 0, 'checked_in', 'booking_com', 'Airport Transfer (Ngurah Rai)', 350_000],
                [3, '103', $dlx->id, -3, 0, 'checked_in', 'agoda', 'Balinese Massage 90 Min', 450_000],
                [4, '104', $dlx->id, -1, 2, 'checked_in', 'booking_com', 'Floating Breakfast Poolside', 280_000],
                [5, '105', $dlx->id, 0, 3, 'confirmed', 'direct', 'Early Check-in Request', 200_000],
                [6, '201', $ste->id, -2, 1, 'checked_in', 'expedia', 'Ubud Full-Day Private Driver', 750_000],
                [7, '202', $ste->id, 0, 2, 'confirmed', 'direct', 'Candlelight Garden Dinner', 650_000],
                [8, '203', $ste->id, 1, 4, 'confirmed', 'airbnb', 'Airport Pickup VIP', 400_000],
                [9, '204', $ste->id, 2, 5, 'confirmed', 'corporate', 'Meeting Room Half-Day', 900_000],
                [10, 'V02', $vla->id, -1, 3, 'checked_in', 'booking_com', 'In-Villa BBQ Private Chef', 1_250_000],
                [11, 'V03', $vla->id, 1, 4, 'confirmed', 'direct', 'Flower Bath & Honeymoon Setup', 550_000],
                [4, '102', $dlx->id, 2, 5, 'confirmed', 'agoda', 'Minibar & Refreshment Pack', 180_000],
                [5, '103', $dlx->id, 3, 6, 'cancelled', 'expedia', null, 0],
            ];

            // Ensure rooms are clean while checking in seed reservations
            Room::query()->where('property_id', $property->id)->update(['housekeeping_status' => 'clean']);

            foreach ($resPlans as [$gIdx, $roomNum, $rtId, $offIn, $offOut, $targetStatus, $source, $addonDesc, $addonMinor]) {
                $guest = $guests[$gIdx];
                $checkIn = $businessDate->addDays($offIn);
                $checkOut = $businessDate->addDays($offOut);

                $exists = Reservation::query()
                    ->where('property_id', $property->id)
                    ->where('primary_guest_id', $guest->id)
                    ->whereDate('check_in_date', $checkIn->toDateString())
                    ->first();

                if ($exists) {
                    continue;
                }

                try {
                    $res = $booking->createReservation(
                        $property,
                        $guest,
                        $checkIn,
                        $checkOut,
                        [['room_type_id' => $rtId, 'room_id' => $rooms[$roomNum]->id]],
                        $source
                    );

                    if ($targetStatus === 'checked_in') {
                        $frontDesk->checkIn($res, $owner->id);
                    } elseif ($targetStatus === 'cancelled') {
                        $res->update(['status' => 'cancelled', 'notes' => 'Guest rescheduled trip via OTA']);
                    }

                    $folio = $folioService->getOrCreatePrimaryFolio($res);
                    if ($addonDesc && $addonMinor > 0 && $folio->entries()->count() === 0) {
                        $folioService->postAddonCharge(
                            $folio,
                            $addonDesc,
                            $addonMinor,
                            $businessDate->toDateString(),
                            true,
                            $owner->id
                        );
                    }
                } catch (\Throwable $e) {
                    // Skip gracefully if date/room already occupied in an existing local DB
                    continue;
                }
            }

            // Restore realistic mixed Housekeeping statuses (inspected, clean, dirty, out_of_order)
            foreach ($roomSpecs as [$num, , , $hkStatus]) {
                Room::query()
                    ->where('property_id', $property->id)
                    ->where('room_number', $num)
                    ->update(['housekeeping_status' => $hkStatus]);
            }

            // 7. Ensure every Reservation has a Folio + at least 10 Payment Transactions (Xendit & Flywire)
            $allReservations = Reservation::query()
                ->where('property_id', $property->id)
                ->with('primaryGuest')
                ->orderBy('id')
                ->get();

            foreach ($allReservations as $idx => $res) {
                $folio = $folioService->getOrCreatePrimaryFolio($res);

                if ($folio->entries()->count() === 0 && $res->status !== 'cancelled') {
                    $folioService->postAddonCharge(
                        $folio,
                        'Welcome Amenity & Spa Voucher',
                        300_000,
                        $businessDate->toDateString(),
                        true,
                        $owner->id
                    );
                }

                $existingTx = PaymentTransaction::query()->where('folio_id', $folio->id)->exists();
                if (! $existingTx && $res->status !== 'cancelled') {
                    $provider = ($idx % 3 === 0) ? 'flywire' : 'xendit';
                    $amount = max(350_000, $folio->balanceMinor());
                    $tx = $paymentGateway->createInvoice(
                        $property,
                        $provider,
                        $amount,
                        $folio->currency_code,
                        $folio->id,
                        [
                            'name' => trim(($res->primaryGuest?->first_name ?? '') . ' ' . ($res->primaryGuest?->last_name ?? '')),
                            'email' => $res->primaryGuest?->email,
                        ]
                    );

                    // Mark half of them as settled/paid with auto-posted ledger entry
                    if ($idx % 2 === 0) {
                        $tx->update([
                            'status' => 'paid',
                            'paid_at' => now()->subHours($idx + 1),
                            'metadata' => array_merge($tx->metadata ?? [], ['folio_settlement_ready' => true]),
                        ]);
                        $folioService->recordOnlinePayment(
                            $folio,
                            $provider,
                            $tx->external_reference,
                            $amount,
                            $businessDate->toDateString(),
                            (int) $tx->id
                        );
                    }
                }
            }

            // 8. Cash Shifts (9 Historical Closed Shifts + 1 Open Shift for Today = 10 Shifts)
            for ($d = 9; $d >= 1; $d--) {
                $shiftDate = $businessDate->subDays($d)->toDateString();
                $opening = 2_000_000;
                $expected = 2_000_000 + ($d * 450_000);
                $variance = ($d % 4 === 0) ? -25_000 : 0;

                CashShift::query()->firstOrCreate(
                    ['property_id' => $property->id, 'user_id' => $owner->id, 'business_date' => $shiftDate],
                    [
                        'status' => 'closed',
                        'opening_cash_minor' => $opening,
                        'expected_cash_minor' => $expected,
                        'actual_cash_minor' => $expected + $variance,
                        'variance_minor' => $variance,
                        'opened_at' => CarbonImmutable::parse($shiftDate . ' 07:00:00'),
                        'closed_at' => CarbonImmutable::parse($shiftDate . ' 22:30:00'),
                        'notes' => $variance === 0 ? 'Balanced shift handover' : 'Minor petty cash receipt pending',
                    ]
                );
            }

            CashShift::query()->firstOrCreate(
                ['property_id' => $property->id, 'user_id' => $owner->id, 'business_date' => $businessDate->toDateString()],
                [
                    'status' => 'open',
                    'opening_cash_minor' => 2_500_000,
                    'expected_cash_minor' => 2_500_000,
                    'opened_at' => now()->subHours(3),
                    'notes' => 'Morning front desk shift active',
                ]
            );

            // 9. Housekeeping Tasks (12 Tasks for Today)
            $hkNotes = [
                'inspected' => 'Supervisor verified linen, minibar, and AC',
                'clean' => 'Turnover cleaned, ready for supervisor check',
                'dirty' => 'Checkout / stayover cleaning scheduled',
                'out_of_order' => 'Plumbing valve replacement in progress',
            ];
            $hkTaskStatusMap = [
                'inspected' => 'completed',
                'clean' => 'completed',
                'dirty' => 'pending',
                'out_of_order' => 'in_progress',
            ];

            foreach ($roomSpecs as [$num, , , $hkStatus]) {
                $room = $rooms[$num];
                HousekeepingTask::query()->firstOrCreate(
                    [
                        'property_id' => $property->id,
                        'room_id' => $room->id,
                        'business_date' => $businessDate->toDateString(),
                    ],
                    [
                        'status' => $hkTaskStatusMap[$hkStatus] ?? 'pending',
                        'assigned_to_user_id' => $owner->id,
                        'notes' => $hkNotes[$hkStatus] ?? 'Standard housekeeping routine',
                        'completed_at' => in_array($hkStatus, ['clean', 'inspected'], true) ? now()->subHours(1) : null,
                    ]
                );
            }

            // 10. Channel Connections (4 OTAs) + Channel Sync Logs (12 Logs)
            $otaDefs = [
                ['booking_com', 'Booking.com', true],
                ['agoda', 'Agoda', true],
                ['expedia', 'Expedia Group', true],
                ['airbnb', 'Airbnb Host Connect', true],
            ];
            $conns = [];
            foreach ($otaDefs as [$code, $name, $active]) {
                $conns[] = ChannelConnection::query()->firstOrCreate(
                    ['tenant_id' => $tenant->id, 'property_id' => $property->id, 'channel_code' => $code],
                    [
                        'name' => $name,
                        'is_active' => $active,
                        'last_synced_at' => now()->subMinutes(15),
                    ]
                );
            }

            $existingLogs = ChannelSyncLog::query()->where('property_id', $property->id)->count();
            for ($i = $existingLogs + 1; $i <= 12; $i++) {
                $conn = $conns[($i - 1) % count($conns)];
                $isInbound = ($i % 3 === 0);
                ChannelSyncLog::create([
                    'tenant_id' => $tenant->id,
                    'property_id' => $property->id,
                    'channel_connection_id' => $conn->id,
                    'direction' => $isInbound ? 'inbound' : 'outbound',
                    'external_event_id' => sprintf('SYNC-%s-%04d', strtoupper(substr($conn->channel_code, 0, 3)), $i),
                    'status' => ($i === 10) ? 'failed' : 'success',
                    'payload_snapshot' => [
                        'action' => $isInbound ? 'reservation_pull' : 'ari_push_14d',
                        'rooms_synced' => 12,
                        'rate_plans' => 10,
                    ],
                    'error_message' => ($i === 10) ? 'Temporary OTA API rate limit (auto-retried)' : null,
                    'processed_at' => now()->subMinutes($i * 25),
                ]);
            }
        });
    }
}
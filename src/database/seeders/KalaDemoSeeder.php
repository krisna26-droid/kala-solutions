<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Http\Controllers\GuestBookingController;
use App\Models\BookingPolicy;
use App\Models\CatalogItem;
use App\Models\Folio;
use App\Models\Guest;
use App\Models\PromoCode;
use App\Models\Property;
use App\Models\PropertyPaymentGateway;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\ReservationAddon;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\TaxRule;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\BookingPolicyService;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Finance\FolioService;
use App\Services\Finance\ManualNightAuditService;
use App\Services\Operations\FrontDeskService;
use App\Services\Operations\HousekeepingService;
use App\Services\Payments\PaymentGatewayService;
use App\Services\Security\RbacSetupService;
use App\Support\ReservationTotals;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;

/**
 * Local demo data (never production). Builds one property, "Kala Surf Villas" (KSV), and drives
 * the app itself through the last HISTORY_DAYS days: bookings, deposits, check-ins, extras, payments,
 * check-outs and a Night Audit every night. Reports therefore show real history, and today has
 * arrivals ready to check in, one departure ready to check out and one with a balance to collect.
 *
 *   php artisan migrate:fresh --seed --seeder=KalaDemoSeeder
 *
 * Logins: the USERS below, all with PASSWORD.
 */
final class KalaDemoSeeder extends Seeder
{
    public const TENANT_SLUG = 'kala-demo';

    public const PROPERTY_CODE = 'KSV';

    public const PASSWORD = 'KalaDemo2026!';

    public const HISTORY_DAYS = 10;

    public const TIMEZONE = 'Asia/Makassar';

    /** One login per role, to show what each role sees. */
    public const USERS = [
        'owner' => 'owner@kala.demo',
        'manager' => 'manager@kala.demo',
        'front_desk' => 'frontdesk@kala.demo',
        'housekeeping' => 'housekeeping@kala.demo',
        'finance' => 'finance@kala.demo',
    ];

    private const NAMES = [
        'owner' => 'Komang Owner',
        'manager' => 'Wayan Manager',
        'front_desk' => 'Ketut Front Desk',
        'housekeeping' => 'Nyoman Housekeeping',
        'finance' => 'Made Finance',
    ];

    /** [code, name, base rate, max guests, rooms, description] */
    private const ROOM_TYPES = [
        ['GDN', 'Garden Room', 900_000, 2, ['101', '102', '103', '104'],
            "Quiet room facing the tropical garden, a short walk to the beach path.\nQueen bed, rain shower, air conditioning and fast Wi-Fi."],
        ['DLX', 'Ocean View Deluxe', 1_400_000, 2, ['201', '202', '203', '204'],
            "Upper floor room with a private balcony looking over the surf break.\nKing bed, bathtub, minibar and a work desk."],
        ['VIL', 'Private Pool Villa', 2_600_000, 3, ['V1', 'V2', 'V3'],
            "One-bedroom villa with its own plunge pool and outdoor living room.\nKing bed, outdoor shower, kitchenette and space for a third guest."],
    ];

    /** [code, name, category, price, taxed, sold online, online pricing, description] */
    private const ITEMS = [
        ['BREAKFAST', 'Breakfast', 'food_beverage', 150_000, true, true, 'per_guest_per_night', 'Balinese or western breakfast at the beach cafe.'],
        ['PICKUP', 'Airport pickup', 'transport', 350_000, true, true, 'per_stay', 'Driver waits at Ngurah Rai arrivals with your name.'],
        ['SURF', 'Surf lesson (2 hours)', 'activity', 450_000, true, true, 'per_guest', 'Small group lesson with a local instructor, board included.'],
        ['BOARD', 'Surfboard rental', 'activity', 150_000, true, true, 'per_night', 'Soft-top or fibreglass board for the length of your stay.'],
        ['MASSAGE', 'Balinese massage (60 min)', 'spa', 400_000, true, false, 'per_stay', null],
        ['BINTANG', 'Bintang 330ml', 'minibar', 45_000, true, false, 'per_stay', null],
        ['LAUNDRY', 'Laundry bag', 'laundry', 75_000, true, false, 'per_stay', null],
    ];

    /** [first, last, email, phone, nationality] */
    private const GUESTS = [
        ['Lukas', 'Weber', 'lukas.weber@example.de', '+49 170 441290', 'DE'],
        ['Putu', 'Mahendra', 'putu.mahendra@example.id', '+62 812 3901 4412', 'ID'],
        ['Chloe', 'Martin', 'chloe.martin@example.fr', '+33 6 44 19 88 21', 'FR'],
        ['Kenji', 'Takahashi', 'kenji.takahashi@example.jp', '+81 90 3321 7740', 'JP'],
        ['Sarah', 'Mitchell', 'sarah.mitchell@example.au', '+61 412 882 910', 'AU'],
        ['Budi', 'Santoso', 'budi.santoso@example.id', '+62 811 2208 9931', 'ID'],
        ['Oliver', 'Bennett', 'oliver.bennett@example.co.uk', '+44 7700 900412', 'GB'],
        ['Nadia', 'Pratiwi', 'nadia.pratiwi@example.id', '+62 813 5510 2290', 'ID'],
        ['Hendrik', 'van Dijk', 'hendrik.vandijk@example.nl', '+31 6 2291 0481', 'NL'],
        ['Mei Lin', 'Tan', 'meilin.tan@example.sg', '+65 9124 8830', 'SG'],
        ['Daniel', 'Carter', 'daniel.carter@example.com', '+1 415 882 1903', 'US'],
        ['Ayu', 'Lestari', 'ayu.lestari@example.id', '+62 819 3611 7024', 'ID'],
        ['Jack', 'Thompson', 'jack.thompson@example.au', '+61 433 120 774', 'AU'],
        ['Sofia', 'Rossi', 'sofia.rossi@example.it', '+39 347 220 1188', 'IT'],
        ['Emma', 'Larsen', 'emma.larsen@example.dk', '+45 22 41 90 33', 'DK'],
        ['Rizky', 'Pratama', 'rizky.pratama@example.id', '+62 857 1122 3344', 'ID'],
        ['Liam', "O'Connor", 'liam.oconnor@example.ie', '+353 87 442 1903', 'IE'],
        ['Hana', 'Kim', 'hana.kim@example.kr', '+82 10 4412 7720', 'KR'],
        ['Mateo', 'Fernandez', 'mateo.fernandez@example.es', '+34 612 44 81 02', 'ES'],
        ['Gede', 'Wirawan', 'gede.wirawan@example.id', '+62 878 6611 2093', 'ID'],
    ];

    /**
     * The stays, with day offsets from today. Each room's stays never overlap.
     *   fate: stay (arrives and leaves inside the history), no_show, cancelled (cancelled when booked),
     *         cancel_today (the guest cancels online today), open (still in house, arriving today or later)
     *   [guest, room, in, out, source, plan, adults, fate, deposit, extras]
     */
    private const STAYS = [
        [0, '101', -10, -7, 'booking_com', 'BAR', 2, 'stay', false, []],
        [1, '102', -9, -6, 'direct', 'BAR', 2, 'stay', true, []],
        [2, '201', -10, -6, 'agoda', 'BAR', 2, 'stay', false, []],
        [3, '202', -8, -5, 'booking_engine', 'BAR', 2, 'stay', true, ['BREAKFAST']],
        [4, 'V1', -9, -5, 'booking_engine', 'NRF', 2, 'stay', true, []],
        [5, '101', -6, -3, 'expedia', 'BAR', 2, 'stay', false, []],
        [6, '203', -6, -2, 'booking_com', 'BAR', 2, 'stay', false, []],
        [7, 'V2', -7, -3, 'direct', 'BAR', 3, 'stay', true, []],
        [8, '102', -5, -2, 'direct', 'BAR', 1, 'stay', false, []],
        [9, '201', -4, -1, 'booking_engine', 'BAR', 2, 'stay', true, ['PICKUP']],
        [10, '204', -3, -1, 'booking_com', 'BAR', 2, 'no_show', false, []],
        [11, '103', -2, 1, 'agoda', 'BAR', 2, 'cancelled', false, []],
        [12, 'V1', -3, 2, 'booking_engine', 'BAR', 2, 'open', true, ['BREAKFAST', 'SURF']],
        [13, '104', -2, 3, 'booking_com', 'BAR', 2, 'open', false, []],
        [14, '202', -2, 2, 'direct', 'BAR', 2, 'open', true, []],
        [15, '203', -1, 4, 'agoda', 'BAR', 2, 'open', false, []],
        [16, '101', -2, 0, 'booking_com', 'BAR', 2, 'open', false, []],
        [17, 'V2', -3, 0, 'direct', 'BAR', 2, 'open', true, []],
        [18, '102', 0, 3, 'booking_engine', 'BAR', 2, 'open', true, ['BREAKFAST']],
        [19, '201', 0, 2, 'booking_com', 'BAR', 2, 'open', false, []],
        [0, 'V3', 0, 4, 'booking_engine', 'NRF', 2, 'open', true, []],
        [3, '204', 1, 4, 'booking_engine', 'BAR', 2, 'open', true, ['PICKUP', 'BOARD']],
        [5, '101', 2, 5, 'agoda', 'BAR', 2, 'open', false, []],
        [7, 'V2', 3, 7, 'booking_com', 'BAR', 2, 'open', false, []],
        [9, '103', 5, 8, 'booking_engine', 'BAR', 2, 'open', true, ['BREAKFAST']],
        [11, '201', 7, 10, 'expedia', 'BAR', 2, 'open', false, []],
        [13, 'V1', 10, 14, 'direct', 'BAR', 2, 'open', true, []],
        [15, '202', 14, 18, 'booking_engine', 'BAR', 2, 'open', true, []],
        [17, '104', 20, 23, 'booking_com', 'BAR', 2, 'open', false, []],
        [1, 'V3', 6, 9, 'booking_engine', 'BAR', 2, 'cancel_today', true, []],
    ];

    /**
     * Typical days between booking and arrival per source. Each stay adds a little on top, so the
     * Sources report shows lead times like a real property's rather than "booked today".
     */
    private const LEAD_DAYS = ['booking_com' => 24, 'agoda' => 17, 'expedia' => 32, 'booking_engine' => 19, 'direct' => 8];

    /** Things guests buy at the desk during their stay: [stay index, day offset, item, quantity]. */
    private const DESK_SALES = [
        [6, -4, 'BINTANG', 4],
        [7, -5, 'MASSAGE', 2],
        [12, -2, 'MASSAGE', 1],
        [14, -1, 'BINTANG', 2],
        [14, -1, 'LAUNDRY', 1],
        [17, -2, 'BINTANG', 3],
    ];

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('The demo seeder never runs in production.');
        }
        if (Tenant::query()->where('slug', self::TENANT_SLUG)->exists()) {
            throw new \RuntimeException('Demo data already exists. For a clean demo run: php artisan migrate:fresh --seed --seeder=KalaDemoSeeder');
        }

        // Today at the property, as a plain date: every stay date is derived from it.
        $today = CarbonImmutable::parse(CarbonImmutable::now(self::TIMEZONE)->toDateString());
        $start = $today->subDays(self::HISTORY_DAYS);

        $tenant = Tenant::create([
            'name' => 'Kala Surf Group (Demo)',
            'slug' => self::TENANT_SLUG,
            'status' => 'active',
            'solo_owner_mode' => false,
        ]);

        $users = $this->users($tenant);

        app(TenantContext::class)->runAs($tenant, function () use ($tenant, $users, $today, $start): void {
            $this->build($tenant, $users, $today, $start);
        });
    }

    /** @return array<string, User> */
    private function users(Tenant $tenant): array
    {
        RbacSetupService::sync();
        $registrar = app(PermissionRegistrar::class);

        $users = [];
        foreach (self::USERS as $role => $email) {
            $user = new User;
            $user->forceFill([
                'tenant_id' => $tenant->id,
                'name' => self::NAMES[$role],
                'email' => $email,
                'email_verified_at' => now(),
                'password' => Hash::make(self::PASSWORD),
            ])->save();

            $registrar->setPermissionsTeamId($tenant->id);
            $user->assignRole($role);
            $registrar->setPermissionsTeamId(null);

            $users[$role] = $user;
        }

        return $users;
    }

    /** @param array<string, User> $users */
    private function build(Tenant $tenant, array $users, CarbonImmutable $today, CarbonImmutable $start): void
    {
        $ownerId = (int) $users['owner']->id;
        $booking = app(ReservationBookingService::class);
        $frontDesk = app(FrontDeskService::class);
        $folios = app(FolioService::class);
        $nightAudit = app(ManualNightAuditService::class);

        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Surf Villas',
            'legal_name' => 'PT Kala Surf Demo',
            'address' => 'Jl. Pantai Bingin, Pecatu, Badung, Bali',
            'phone' => '+62 361 000 000',
            'billing_email' => 'stay@kalasurf.test',
            'code' => self::PROPERTY_CODE,
            'timezone' => self::TIMEZONE,
            'currency_code' => 'IDR',
            'current_business_date' => $start->toDateString(),
            'night_audit_hour' => 2,
        ]);
        $base = ['tenant_id' => $tenant->id, 'property_id' => $property->id];

        TaxRule::create($base + ['code' => 'SVC', 'name' => 'Service Charge 10%', 'kind' => TaxRule::KIND_SERVICE_CHARGE,
            'rate_bps' => 1000, 'is_compound' => false, 'is_inclusive' => false, 'calculation_order' => 1, 'is_active' => true]);
        TaxRule::create($base + ['code' => 'PB1', 'name' => 'PB1 Local Tax 10%', 'kind' => TaxRule::KIND_TAX,
            'rate_bps' => 1000, 'is_compound' => true, 'is_inclusive' => false, 'calculation_order' => 2, 'is_active' => true]);

        $policies = [
            'BAR' => BookingPolicy::create($base + [
                'name' => 'Flexible',
                'description' => 'For plans that may still change.',
                'free_cancellation_days' => 2,
                'cancellation_penalty_type' => 'first_night',
                'no_show_penalty_type' => 'first_night',
                'deposit_type' => 'percent',
                'deposit_percent' => 30,
                'is_default' => true,
            ]),
            'NRF' => BookingPolicy::create($base + [
                'name' => 'Non-refundable',
                'description' => 'Our lowest price, for dates that are settled.',
                'free_cancellation_days' => null,
                'cancellation_penalty_type' => 'full_stay',
                'no_show_penalty_type' => 'full_stay',
                'deposit_type' => 'full_stay',
                'is_default' => false,
            ]),
        ];

        $horizon = app(InventoryHorizonService::class);
        $typeOfRoom = [];
        $rooms = [];
        $plans = [];
        foreach (self::ROOM_TYPES as [$code, $name, $rate, $maxGuests, $numbers, $description]) {
            $type = RoomType::create($base + [
                'code' => $code, 'name' => $name, 'description' => $description,
                'max_occupancy' => $maxGuests, 'base_rate_minor' => $rate, 'currency_code' => 'IDR', 'is_active' => true,
            ]);

            foreach ($numbers as $number) {
                $typeOfRoom[$number] = $code;
                $rooms[$number] = Room::create($base + [
                    'room_type_id' => $type->id, 'room_number' => $number,
                    'floor' => str_starts_with($number, 'V') ? 'Villa' : substr($number, 0, 1),
                    'housekeeping_status' => 'clean', 'is_active' => true,
                ]);
            }

            $plans[$code]['BAR'] = RatePlan::create($base + [
                'room_type_id' => $type->id, 'code' => "{$code}-BAR", 'name' => 'Best Available Rate',
                'meal_plan' => 'RO', 'base_rate_minor' => $rate, 'base_occupancy' => 2, 'extra_person_rate_minor' => 250_000,
                'is_active' => true, 'booking_policy_id' => $policies['BAR']->id,
            ]);
            $plans[$code]['NRF'] = RatePlan::create($base + [
                'room_type_id' => $type->id, 'code' => "{$code}-NRF", 'name' => 'Pay now and save 10%',
                'meal_plan' => 'RO', 'base_rate_minor' => (int) round($rate * 0.9), 'base_occupancy' => 2, 'extra_person_rate_minor' => 250_000,
                'is_active' => true, 'booking_policy_id' => $policies['NRF']->id,
            ]);

            $horizon->generateHorizonForRoomType($type, $start, 12);
        }

        $items = [];
        foreach (self::ITEMS as [$code, $name, $category, $price, $taxed, $online, $pricing, $description]) {
            $items[$code] = CatalogItem::create($base + [
                'code' => $code, 'name' => $name, 'category' => $category, 'price_minor' => $price,
                'apply_taxes' => $taxed, 'is_active' => true, 'sold_online' => $online,
                'online_pricing' => $pricing, 'description' => $description,
            ]);
        }

        PromoCode::create($base + ['code' => 'SURF15', 'name' => 'Surf season 15% off', 'discount_type' => 'percent',
            'discount_value' => 15, 'bookable_from' => $start->toDateString(), 'bookable_until' => $today->addDays(90)->toDateString(),
            'min_nights' => 1, 'times_used' => 0, 'is_active' => true]);
        PromoCode::create($base + ['code' => 'STAY3', 'name' => 'IDR 300,000 off 3+ nights', 'discount_type' => 'amount',
            'discount_value' => 300_000, 'min_nights' => 3, 'max_uses' => 50, 'times_used' => 0, 'is_active' => true]);
        PromoCode::create($base + ['code' => 'EARLYBIRD', 'name' => 'Early bird (ended)', 'discount_type' => 'percent',
            'discount_value' => 20, 'bookable_until' => $today->subDays(1)->toDateString(), 'min_nights' => 1,
            'times_used' => 12, 'is_active' => true]);

        PropertyPaymentGateway::create($base + ['provider' => 'xendit', 'mode' => 'simulated',
            'base_url' => 'https://api.xendit.co', 'is_active' => true]);

        $guests = [];
        foreach (self::GUESTS as $i => [$first, $last, $email, $phone, $nationality]) {
            $guests[$i] = Guest::create(['tenant_id' => $tenant->id, 'first_name' => $first, 'last_name' => $last,
                'email' => $email, 'phone' => $phone]);
            $guests[$i]->forceFill(['nationality_code' => $nationality])->save();
        }

        // Every stay is booked while the property is still at the start of the history.
        $reservations = [];
        foreach (self::STAYS as $index => [$guestIndex, $roomNumber, $in, $out, $source, $planCode, $adults, $fate, $deposit, $extras]) {
            $room = $rooms[$roomNumber];
            $plan = $plans[$typeOfRoom[$roomNumber]][$planCode];
            $checkIn = $today->addDays($in);
            $checkOut = $today->addDays($out);
            $nights = $horizon->expandNights($checkIn, $checkOut);

            $reservation = $booking->createReservation(
                $property,
                $guests[$guestIndex],
                $checkIn,
                $checkOut,
                [['room_type_id' => $room->room_type_id, 'room_id' => $room->id,
                    'rate_plan_id' => $source === 'booking_engine' ? (int) $plan->id : null,
                    'nightly_rates' => array_fill_keys($nights, (int) $plan->base_rate_minor)]],
                $source,
                null,
                true,
                $policies[$planCode],
            );
            $reservation->update(['adults' => $adults]);

            foreach ($extras as $code) {
                $item = $items[$code];
                ReservationAddon::create($base + [
                    'reservation_id' => $reservation->id, 'catalog_item_id' => $item->id, 'code' => $item->code,
                    'name' => $item->name, 'pricing' => $item->online_pricing, 'unit_price_minor' => (int) $item->price_minor,
                    'guests' => $adults, 'apply_taxes' => (bool) $item->apply_taxes,
                ]);
            }
            if ($extras !== []) {
                $reservation->update(['estimated_total_minor' => ReservationTotals::for($reservation->fresh())['total_minor']]);
            }

            if ($deposit) {
                $this->payDepositOnline($property, $reservation->fresh(), $start);
            }
            if ($fate === 'cancelled') {
                $frontDesk->cancel($reservation->fresh(), $ownerId, 'Guest changed travel plans');
            }

            $reservations[$index] = $reservation;
        }

        // Drive the property day by day up to today.
        for ($offset = -self::HISTORY_DAYS; $offset < 0; $offset++) {
            $businessDate = $today->addDays($offset)->toDateString();

            foreach (self::STAYS as $index => $stay) {
                if ($stay[3] === $offset && $reservations[$index]->fresh()->status === 'checked_in') {
                    $this->settleAndCheckOut($reservations[$index], $businessDate, $ownerId);
                }
            }

            foreach (self::STAYS as $index => $stay) {
                if ($stay[2] === $offset && in_array($stay[7], ['stay', 'open'], true)) {
                    $this->setRoomStatus($rooms[$stay[1]], 'clean', $ownerId);
                    $frontDesk->checkIn($reservations[$index]->fresh(), $ownerId);
                }
            }

            foreach (self::DESK_SALES as [$stayIndex, $day, $code, $quantity]) {
                if ($day === $offset) {
                    $folios->sellCatalogItem($folios->getOrCreatePrimaryFolio($reservations[$stayIndex]->fresh()), $items[$code], $quantity, $businessDate, $ownerId);
                }
            }

            $nightAudit->run($property->fresh(), $ownerId);
        }

        // Today: one departure has paid and can leave; the other still owes the balance.
        foreach (self::STAYS as $index => $stay) {
            if ($stay[3] === 0 && $stay[8] === false) {
                $this->payBalance($reservations[$index], $today->toDateString(), $ownerId);
            }
            if ($stay[7] === 'cancel_today') {
                $frontDesk->cancel($reservations[$index]->fresh(), null, GuestBookingController::CANCEL_REASON);
            }
        }

        // Rooms for today's arrivals are inspected and ready; the rest keep what the day left them.
        foreach (self::STAYS as $stay) {
            if ($stay[2] === 0) {
                $this->setRoomStatus($rooms[$stay[1]], 'inspected', $ownerId);
            }
        }
        $this->setRoomStatus($rooms['103'], 'dirty', $ownerId);

        $this->backdateBookings($reservations, $today);
    }

    /**
     * Every stay was created at seeding time; give each one the moment a guest would have booked it,
     * some days before arrival and never later than yesterday, at a daytime hour at the property.
     *
     * @param array<int, Reservation> $reservations
     */
    private function backdateBookings(array $reservations, CarbonImmutable $today): void
    {
        $latest = $today->subDay();
        foreach (self::STAYS as $index => [, , $in, , $source]) {
            $booked = $today->addDays($in)->subDays((self::LEAD_DAYS[$source] ?? 14) + ($index % 5) * 3);
            if ($booked->greaterThan($latest)) {
                $booked = $latest;
            }
            $at = CarbonImmutable::parse($booked->toDateString() . ' 09:00:00', self::TIMEZONE)
                ->addHours($index % 10)
                ->addMinutes(($index * 17) % 60)
                ->utc();

            DB::table('reservations')->where('id', $reservations[$index]->id)->update(['created_at' => $at->format('Y-m-d H:i:s')]);
        }
    }

    /**
     * Housekeeping marks the room the way staff would, which also closes its open turnover tasks.
     * The room is read fresh: check-out marks a room dirty in the database, so the model held here
     * may still say "clean" and saving it would change nothing.
     */
    private function setRoomStatus(Room $room, string $status, int $userId): void
    {
        app(HousekeepingService::class)->updateRoomStatus($room->fresh(), $status, $userId);
    }

    /** A guest paying the booking deposit on the (simulated) payment link. */
    private function payDepositOnline(Property $property, Reservation $reservation, CarbonImmutable $businessDate): void
    {
        $amount = app(BookingPolicyService::class)->depositDueFor($reservation);
        if ($amount <= 0) {
            return;
        }

        $folio = app(FolioService::class)->getOrCreatePrimaryFolio($reservation);
        $guest = $reservation->primaryGuest;
        $tx = app(PaymentGatewayService::class)->createInvoice($property, 'xendit', $amount, 'IDR', $folio->id, [
            'name' => trim($guest->first_name . ' ' . $guest->last_name),
            'email' => $guest->email,
        ]);
        $tx->update(['status' => 'paid', 'paid_at' => now()]);
        app(FolioService::class)->recordOnlinePayment($folio, 'xendit', $tx->external_reference, $amount, $businessDate->toDateString(), (int) $tx->id);
    }

    private function payBalance(Reservation $reservation, string $businessDate, int $userId): void
    {
        foreach (Folio::query()->where('reservation_id', $reservation->id)->get() as $folio) {
            $balance = $folio->balanceMinor();
            if ($balance > 0) {
                app(FolioService::class)->recordPayment($folio, 'edc', $balance, $businessDate, null, $userId, 'Card at check-out');
            }
        }
    }

    private function settleAndCheckOut(Reservation $reservation, string $businessDate, int $userId): void
    {
        $this->payBalance($reservation, $businessDate, $userId);
        app(FrontDeskService::class)->checkOut($reservation->fresh(), $userId);
    }
}

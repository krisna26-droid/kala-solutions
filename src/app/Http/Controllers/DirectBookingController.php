<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\LocalTime;
use App\Events\TapeChartUpdated;
use App\Mail\DirectBookingConfirmationMail;
use App\Exceptions\BookingConflictException;
use App\Models\BookingPolicy;
use App\Models\CatalogItem;
use App\Models\Folio;
use App\Models\Guest;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\ReservationAddon;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\RoomTypePhoto;
use App\Models\RoomTypeDailyInventory;
use App\Models\TaxRule;
use App\Models\Tenant;
use App\Services\Booking\AddonPricing;
use App\Services\Booking\BookingPolicyService;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Finance\FolioService;
use App\Services\Booking\PromoCodeService;
use App\Services\Booking\PromoCodeUsedUp;
use App\Services\Finance\TaxCalculatorService;
use App\Services\Payments\PaymentGatewayService;
use App\Services\Pricing\RateRestrictionService;
use App\Support\ReservationTotals;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;

class DirectBookingController extends Controller
{
    /** Longest stay the public engine takes in one booking; longer stays go through the property. */
    public const MAX_NIGHTS = 30;

    public function show(
        Request $request,
        string $propertyCode,
        TenantContext $tenantContext,
        RateRestrictionService $rateService,
        TaxCalculatorService $taxCalculator
    ): Response {
        [$tenant, $property] = $this->resolveActivePublicProperty($propertyCode);

        return $tenantContext->runAs($tenant, function () use ($request, $property, $rateService, $taxCalculator): Response {
            $defaultCheckIn = $property->current_business_date
                ? $property->current_business_date->toDateString()
                : now($property->timezone ?: 'Asia/Makassar')->toDateString();

            $checkInInput = (string) $request->query('check_in', $defaultCheckIn);
            $checkInCarbon = CarbonImmutable::hasFormat($checkInInput, 'Y-m-d')
                ? CarbonImmutable::parse($checkInInput)
                : CarbonImmutable::parse($defaultCheckIn);

            $defaultCheckOut = $checkInCarbon->addDays(2)->toDateString();
            $checkOutInput = (string) $request->query('check_out', $defaultCheckOut);
            $checkOutCarbon = CarbonImmutable::hasFormat($checkOutInput, 'Y-m-d')
                ? CarbonImmutable::parse($checkOutInput)
                : CarbonImmutable::parse($defaultCheckOut);

            if ($checkOutCarbon->lte($checkInCarbon)) {
                $checkOutCarbon = $checkInCarbon->addDay();
            }

            // Never offer nights before the property's business date; keep the asked length, capped.
            $askedNights = min(self::MAX_NIGHTS, (int) $checkInCarbon->diffInDays($checkOutCarbon));
            $earliest = CarbonImmutable::parse($defaultCheckIn);
            if ($checkInCarbon->lt($earliest)) {
                $checkInCarbon = $earliest;
            }
            $checkOutCarbon = $checkInCarbon->addDays(max(1, $askedNights));

            $adults = max(1, min((int) $request->query('adults', 2), 10));
            $checkIn = $checkInCarbon->toDateString();
            $checkOut = $checkOutCarbon->toDateString();

            $stayDates = [];
            foreach (CarbonPeriod::create($checkIn, '1 day', $checkOut)->excludeEndDate() as $day) {
                $stayDates[] = $day->toDateString();
            }
            $nights = count($stayDates);

            $taxRules = TaxRule::query()
                ->where('property_id', $property->id)
                ->where('is_active', true)
                ->orderBy('calculation_order')
                ->get();

            $roomTypes = RoomType::query()
                ->where('property_id', $property->id)
                ->where('is_active', true)
                ->with('photos')
                ->orderBy('base_rate_minor')
                ->get();

            $activeRoomCounts = Room::query()
                ->where('property_id', $property->id)
                ->where('is_active', true)
                ->select('room_type_id', DB::raw('COUNT(*) as cnt'))
                ->groupBy('room_type_id')
                ->pluck('cnt', 'room_type_id');

            $blockedByTypeDate = DB::table('room_nights')
                ->join('rooms', 'rooms.id', '=', 'room_nights.room_id')
                ->where('room_nights.tenant_id', $property->tenant_id)
                ->where('room_nights.property_id', $property->id)
                ->whereIn('room_nights.stay_date', $stayDates)
                ->where('rooms.is_active', true)
                ->select('rooms.room_type_id', 'room_nights.stay_date', DB::raw('COUNT(*) as blocked'))
                ->groupBy('rooms.room_type_id', 'room_nights.stay_date')
                ->get()
                ->groupBy('room_type_id');

            $invByType = RoomTypeDailyInventory::query()
                ->where('property_id', $property->id)
                ->whereIn('stay_date', $stayDates)
                ->get()
                ->groupBy('room_type_id');

            $ratePlansByType = RatePlan::query()
                ->where('property_id', $property->id)
                ->where('is_active', true)
                ->orderBy('base_rate_minor')
                ->get()
                ->groupBy('room_type_id');

            // A type whose every plan was switched off is off sale; only a type that never had a
            // plan is sold at its base rate.
            $typesWithPlans = RatePlan::query()
                ->where('property_id', $property->id)
                ->distinct()
                ->pluck('room_type_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            // C8.2b: a promo code the guest entered. A code that fails for the whole stay is
            // explained once; a plan the code is not for shows its own reason.
            $promoService = app(PromoCodeService::class);
            $promoInput = PromoCodeService::normalize((string) $request->query('promo', ''));
            $promo = $promoInput !== '' ? $promoService->find($property, $promoInput) : null;
            $promoReason = $promoInput !== ''
                ? $promoService->refusalForStay($promo, $checkInCarbon, $nights, CarbonImmutable::parse($defaultCheckIn))
                : null;
            $activePromo = $promoInput !== '' && $promoReason === null ? $promo : null;
            $applyPromo = function (array $nightly, ?int $planId) use ($activePromo, $promoService): array {
                if ($activePromo === null) {
                    return [$nightly, ['promo_applied' => false, 'promo_refusal' => null, 'promo_discount_minor' => 0]];
                }
                $refusal = $promoService->refusalForPlan($activePromo, $planId);
                if ($refusal !== null) {
                    return [$nightly, ['promo_applied' => false, 'promo_refusal' => $refusal, 'promo_discount_minor' => 0]];
                }
                $discounted = $promoService->discount($activePromo, $nightly);

                return [$discounted['rates'], ['promo_applied' => $discounted['discount'] > 0, 'promo_refusal' => null, 'promo_discount_minor' => $discounted['discount']]];
            };

            $offers = $roomTypes->map(function (RoomType $rt) use (
                $property,
                $applyPromo,
                $typesWithPlans,
                $activeRoomCounts,
                $blockedByTypeDate,
                $invByType,
                $ratePlansByType,
                $stayDates,
                $nights,
                $checkIn,
                $checkOut,
                $adults,
                $rateService,
                $taxCalculator,
                $taxRules
            ): ?array {
                $plans = $ratePlansByType->get($rt->id) ?? collect();
                if ($plans->isEmpty() && in_array((int) $rt->id, $typesWithPlans, true)) {
                    return null;
                }

                $totalRooms = (int) ($activeRoomCounts[$rt->id] ?? 0);
                $typeBlocks = ($blockedByTypeDate->get($rt->id) ?? collect())->keyBy('stay_date');
                $typeInv = ($invByType->get($rt->id) ?? collect())->keyBy(fn ($r) => $r->stay_date->toDateString());

                $availableUnits = $totalRooms;
                foreach ($stayDates as $date) {
                    $blocked = (int) ($typeBlocks->get($date)->blocked ?? 0);
                    $physicalFree = max(0, $totalRooms - $blocked);
                    $invRow = $typeInv->get($date);
                    if ($invRow) {
                        $invFree = max(0, (int) $invRow->total_rooms - (int) $invRow->ooo_rooms - (int) $invRow->booked_count);
                        $availableUnits = min($availableUnits, $physicalFree, $invFree);
                    } else {
                        $availableUnits = min($availableUnits, $physicalFree);
                    }
                }

                $planQuotes = [];

                if ($plans->isEmpty()) {
                    [$nightly, $promoFields] = $applyPromo(array_fill_keys($stayDates, (int) $rt->base_rate_minor), null);
                    $baseSubtotal = array_sum($nightly);
                    $taxed = $taxCalculator->calculate($baseSubtotal, $taxRules);
                    $original = $promoFields['promo_applied']
                        ? $taxCalculator->calculate((int) $rt->base_rate_minor * $nights, $taxRules)['total_minor']
                        : $taxed['total_minor'];
                    $planQuotes[] = $promoFields + ['original_total_minor' => $original] + [
                        'id' => null,
                        'code' => 'STANDARD',
                        'name' => 'Best Available Rate',
                        'meal_plan' => 'RO',
                        'bookable' => $availableUnits > 0 && $adults <= $rt->max_occupancy,
                        'restriction_message' => $adults > $rt->max_occupancy ? "Max occupancy is {$rt->max_occupancy} guest(s)." : null,
                        'subtotal_minor' => $taxed['net_minor'],
                        'tax_lines' => $taxed['lines'],
                        'total_minor' => $taxed['total_minor'],
                        'per_night_minor' => $nights > 0 ? intdiv($baseSubtotal, $nights) : $baseSubtotal,
                    ];
                } else {
                    foreach ($plans as $plan) {
                        try {
                            $quote = $rateService->quoteStay($plan, $checkIn, $checkOut, $adults);
                            $nightly = [];
                            foreach ($quote['nightly_breakdown'] as $line) {
                                $nightly[$line['date']] = (int) $line['subtotal_minor'];
                            }
                            [$discounted, $promoFields] = $applyPromo($nightly, (int) $plan->id);
                            $roomSubtotal = $promoFields['promo_applied'] ? array_sum($discounted) : (int) $quote['total_minor'];
                            $taxed = $taxCalculator->calculate($roomSubtotal, $taxRules);
                            $original = $promoFields['promo_applied']
                                ? $taxCalculator->calculate((int) $quote['total_minor'], $taxRules)['total_minor']
                                : $taxed['total_minor'];
                            $planQuotes[] = $promoFields + ['original_total_minor' => $original] + [
                                'id' => $plan->id,
                                'code' => $plan->code,
                                'name' => $plan->name,
                                'meal_plan' => $plan->meal_plan,
                                'bookable' => $availableUnits > 0 && $adults <= $rt->max_occupancy,
                                'restriction_message' => $adults > $rt->max_occupancy ? "Max occupancy is {$rt->max_occupancy} guest(s)." : null,
                                'subtotal_minor' => $taxed['net_minor'],
                                'tax_lines' => $taxed['lines'],
                                'total_minor' => $taxed['total_minor'],
                                'per_night_minor' => $nights > 0 ? intdiv($roomSubtotal, $nights) : $roomSubtotal,
                            ];
                        } catch (DomainException $e) {
                            $planQuotes[] = [
                                'promo_applied' => false,
                                'promo_refusal' => null,
                                'promo_discount_minor' => 0,
                                'original_total_minor' => (int) $plan->base_rate_minor * $nights,
                                'id' => $plan->id,
                                'code' => $plan->code,
                                'name' => $plan->name,
                                'meal_plan' => $plan->meal_plan,
                                'bookable' => false,
                                'restriction_message' => $e->getMessage(),
                                'subtotal_minor' => (int) $plan->base_rate_minor * $nights,
                                'tax_lines' => [],
                                'total_minor' => (int) $plan->base_rate_minor * $nights,
                                'per_night_minor' => (int) $plan->base_rate_minor,
                            ];
                        }
                    }
                }

                return [
                    'id' => $rt->id,
                    'code' => $rt->code,
                    'name' => $rt->name,
                    // C8.3: what the guest is buying, cover photo first.
                    'description' => $rt->description,
                    'photos' => $rt->photos->map(fn (RoomTypePhoto $photo): array => $photo->toGallery($property))->values()->all(),
                    'max_occupancy' => (int) $rt->max_occupancy,
                    'total_rooms' => $totalRooms,
                    'available_units' => $availableUnits,
                    'plans' => $planQuotes,
                ];
            })->filter()->values()->all();

            // Terms a new booking would carry on each plan (its own policy, else the property
            // default), and what the guest pays now under them.
            $policy = BookingPolicy::defaultFor($property);
            $policies = BookingPolicy::query()->where('property_id', $property->id)->get()->keyBy('id');
            $planPolicyIds = $ratePlansByType->flatten()->mapWithKeys(fn (RatePlan $rp) => [$rp->id => $rp->booking_policy_id])->all();
            $policyService = app(BookingPolicyService::class);
            foreach ($offers as &$offer) {
                foreach ($offer['plans'] as &$plan) {
                    $planPolicy = $policies->get($planPolicyIds[$plan['id'] ?? 0] ?? 0) ?? $policy;
                    $plan['policy'] = $planPolicy?->only(BookingPolicy::PUBLIC_FIELDS);
                    $plan['deposit_due_minor'] = $policyService->depositDue($planPolicy?->toSnapshot(), (int) $plan['total_minor'], $nights);
                }
                unset($plan);
            }
            unset($offer);

            // C8.2c: extras the property sells online, counted and priced for this stay and party.
            $addonPricing = app(AddonPricing::class);
            $addons = CatalogItem::query()
                ->where('property_id', $property->id)
                ->where('is_active', true)
                ->where('sold_online', true)
                ->orderBy('name')
                ->orderBy('code')
                ->get()
                ->map(function (CatalogItem $item) use ($addonPricing, $stayDates, $adults, $taxRules): array {
                    $quote = $addonPricing->quote(
                        (int) $item->price_minor,
                        (bool) $item->apply_taxes,
                        AddonPricing::schedule($item->online_pricing, $adults, $stayDates),
                        $taxRules,
                    );

                    return [
                        'id' => $item->id,
                        'code' => $item->code,
                        'name' => $item->name,
                        'description' => $item->description,
                        'pricing' => $item->online_pricing,
                        'unit_price_minor' => (int) $item->price_minor,
                        'quantity' => $quote['quantity'],
                        'subtotal_minor' => $quote['subtotal_minor'],
                        'total_minor' => $quote['total_minor'],
                    ];
                })
                ->values()
                ->all();

            return Inertia::render('Public/Book', [
                'property' => [
                    'id' => $property->id,
                    'name' => $property->name,
                    'code' => $property->code,
                    'currency_code' => $property->currency_code ?? 'IDR',
                    'timezone' => $property->timezone ?? 'Asia/Makassar',
                    'current_business_date' => $defaultCheckIn,
                ],
                'search' => [
                    'check_in' => $checkIn,
                    'check_out' => $checkOut,
                    'nights' => $nights,
                    'adults' => $adults,
                ],
                'offers' => $offers,
                'addons' => $addons,
                'policy' => $policy?->only(BookingPolicy::PUBLIC_FIELDS),
                'promo' => $promoInput === '' ? null : [
                    'code' => $promoInput,
                    'name' => $activePromo?->name,
                    'discount_type' => $activePromo?->discount_type,
                    'discount_value' => $activePromo !== null ? (int) $activePromo->discount_value : null,
                    'status' => $promoReason === null ? 'applied' : 'invalid',
                    'reason' => $promoReason,
                ],
            ]);
        });
    }

    public function checkout(
        Request $request,
        string $propertyCode,
        TenantContext $tenantContext,
        InventoryHorizonService $horizonService,
        ReservationBookingService $bookingService,
        RateRestrictionService $rateService,
        FolioService $folioService,
        PaymentGatewayService $paymentGateway,
        BookingPolicyService $policyService
    ): RedirectResponse {
        [$tenant, $property] = $this->resolveActivePublicProperty($propertyCode);

        $earliestCheckIn = $property->current_business_date
            ? $property->current_business_date->toDateString()
            : now($property->timezone ?: 'Asia/Makassar')->toDateString();

        $data = $request->validate([
            'room_type_id' => ['required', 'integer'],
            'rate_plan_id' => ['nullable', 'integer'],
            'check_in_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:' . $earliestCheckIn],
            'check_out_date' => [
                'required',
                'date_format:Y-m-d',
                'after:check_in_date',
                function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
                    $checkIn = (string) $request->input('check_in_date');
                    if (! CarbonImmutable::hasFormat($checkIn, 'Y-m-d') || ! CarbonImmutable::hasFormat((string) $value, 'Y-m-d')) {
                        return;
                    }
                    if (CarbonImmutable::parse($checkIn)->diffInDays(CarbonImmutable::parse((string) $value)) > self::MAX_NIGHTS) {
                        $fail('Online bookings are limited to ' . self::MAX_NIGHTS . ' nights. Please contact the property for longer stays.');
                    }
                },
            ],
            'adults' => ['required', 'integer', 'min:1', 'max:10'],
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:40'],
            'nationality_code' => ['nullable', 'string', 'size:2'],
            'notes' => ['nullable', 'string', 'max:500'],
            'promo_code' => ['nullable', 'string', 'max:30'],
            'addons' => ['nullable', 'array', 'max:20'],
            'addons.*' => ['integer', 'distinct'],
        ]);

        return $tenantContext->runAs($tenant, function () use (
            $property,
            $data,
            $horizonService,
            $bookingService,
            $rateService,
            $folioService,
            $paymentGateway,
            $policyService
        ): RedirectResponse {
            $roomType = RoomType::query()
                ->where('property_id', $property->id)
                ->where('is_active', true)
                ->findOrFail((int) $data['room_type_id']);

            $adults = (int) $data['adults'];
            if ($adults > $roomType->max_occupancy) {
                return back()->withErrors(['adults' => "Maximum occupancy for {$roomType->name} is {$roomType->max_occupancy}."]);
            }

            $checkIn = CarbonImmutable::parse($data['check_in_date']);
            $checkOut = CarbonImmutable::parse($data['check_out_date']);
            $stayDates = $horizonService->expandNights($checkIn, $checkOut);

            // 1. Validate Rate Plan & compute nightly breakdown
            $nightlyRates = [];
            $typePlans = RatePlan::query()
                ->where('property_id', $property->id)
                ->where('room_type_id', $roomType->id)
                ->get(['id', 'is_active']);

            if (empty($data['rate_plan_id']) && $typePlans->isNotEmpty()) {
                // The bare base rate is only on offer for a type that has no plans at all.
                return back()->with('error', "Pilih rate plan untuk {$roomType->name}.");
            }

            if (! empty($data['rate_plan_id'])) {
                $ratePlan = RatePlan::query()
                    ->where('property_id', $property->id)
                    ->where('room_type_id', $roomType->id)
                    ->findOrFail((int) $data['rate_plan_id']);

                if (! $ratePlan->is_active) {
                    return back()->with('error', "Rate plan {$ratePlan->name} sudah tidak dijual.");
                }

                try {
                    $quote = $rateService->quoteStay($ratePlan, $checkIn->toDateString(), $checkOut->toDateString(), $adults);
                } catch (DomainException $e) {
                    return back()->with('error', $e->getMessage());
                }

                foreach ($quote['nightly_breakdown'] as $line) {
                    $nightlyRates[$line['date']] = (int) $line['subtotal_minor'];
                }
            } else {
                foreach ($stayDates as $date) {
                    $nightlyRates[$date] = (int) $roomType->base_rate_minor;
                }
            }

            // 1b. A promo code must still apply to this stay and plan; its discount comes off the
            // nightly prices that get locked, so tax, deposit, folios and reports follow.
            $promoService = app(PromoCodeService::class);
            $promo = null;
            $promoDiscount = 0;
            $promoCode = PromoCodeService::normalize($data['promo_code'] ?? null);
            if ($promoCode !== '') {
                $promo = $promoService->find($property, $promoCode);
                $businessDate = CarbonImmutable::parse($property->current_business_date ?? now($property->timezone ?: 'UTC')->toDateString());
                $reason = $promoService->refusalForStay($promo, $checkIn, count($stayDates), $businessDate)
                    ?? $promoService->refusalForPlan($promo, isset($ratePlan) ? (int) $ratePlan->id : null);
                if ($reason !== null) {
                    return back()->withErrors(['promo_code' => self::promoMessage($reason)])->withInput();
                }
                $discounted = $promoService->discount($promo, $nightlyRates);
                $nightlyRates = $discounted['rates'];
                $promoDiscount = $discounted['discount'];
            }

            // 1c. Extras must still be sold online at this property; the price comes from the catalog.
            $addonIds = array_values(array_map('intval', $data['addons'] ?? []));
            $addonItems = $addonIds === [] ? collect() : CatalogItem::query()
                ->where('property_id', $property->id)
                ->where('is_active', true)
                ->where('sold_online', true)
                ->whereIn('id', $addonIds)
                ->get()
                ->keyBy('id');
            if ($addonItems->count() !== count($addonIds)) {
                return back()->withErrors(['addons' => 'One of the extras you picked is no longer available. Please review your extras.'])->withInput();
            }

            // 2. Ensure booking horizon exists for this room type
            $existingHorizon = RoomTypeDailyInventory::query()
                ->where('property_id', $property->id)
                ->where('room_type_id', $roomType->id)
                ->whereIn('stay_date', $stayDates)
                ->count();

            if ($existingHorizon < count($stayDates)) {
                $horizonService->generateHorizonForRoomType($roomType, $checkIn, 18);
            }

            // 3. Pick an available active physical room so it renders directly on Tape Chart
            $candidateRooms = Room::query()
                ->where('property_id', $property->id)
                ->where('room_type_id', $roomType->id)
                ->where('is_active', true)
                ->orderBy('room_number')
                ->get();

            $allocatedRoomId = null;
            foreach ($candidateRooms as $candidate) {
                $conflict = DB::table('room_nights')
                    ->where('room_id', $candidate->id)
                    ->whereIn('stay_date', $stayDates)
                    ->exists();

                if (! $conflict) {
                    $allocatedRoomId = $candidate->id;
                    break;
                }
            }

            if ($allocatedRoomId === null) {
                return back()->with('error', 'Selected room type is sold out for these dates.');
            }

            // 4. Create Guest & Atomic Reservation
            $guest = Guest::create([
                'first_name' => trim($data['first_name']),
                'last_name' => trim($data['last_name']),
                'email' => strtolower(trim($data['email'])),
                'phone' => ! empty($data['phone']) ? trim($data['phone']) : null,
                'nationality_code' => ! empty($data['nationality_code']) ? strtoupper(trim($data['nationality_code'])) : null,
            ]);

            // The booking carries the terms of the plan it is sold on; a plan without its own policy
            // (or the bare base rate) follows the property default.
            $planPolicy = isset($ratePlan) && $ratePlan->booking_policy_id !== null
                ? BookingPolicy::query()->where('property_id', $property->id)->find($ratePlan->booking_policy_id)
                : null;

            try {
                // The code is used up in the same transaction as the booking, so a failed booking
                // gives the use back and two guests cannot both take the last use.
                $reservation = DB::transaction(function () use (
                    $bookingService, $property, $guest, $checkIn, $checkOut, $roomType, $allocatedRoomId,
                    $nightlyRates, $data, $planPolicy, $promo, $promoService, $promoDiscount, $addonIds, $addonItems, $adults
                ) {
                    if ($promo !== null && ! $promoService->redeem($promo)) {
                        throw new PromoCodeUsedUp();
                    }

                    $reservation = $bookingService->createReservation(
                        property: $property,
                        primaryGuest: $guest,
                        checkIn: $checkIn,
                        checkOut: $checkOut,
                        roomRequests: [[
                            'room_type_id' => $roomType->id,
                            'room_id' => $allocatedRoomId,
                            'nightly_rates' => $nightlyRates,
                        ]],
                        source: 'booking_engine',
                        notes: $data['notes'] ?? null,
                        policy: $planPolicy,
                    );

                    if ($promo !== null) {
                        $reservation->update([
                            'promo_code_id' => $promo->id,
                            'promo_snapshot' => $promoService->snapshot($promo, $promoDiscount),
                        ]);
                    }

                    // Each extra keeps the name, counting rule, price and tax treatment it was sold at.
                    foreach ($addonIds as $addonId) {
                        $item = $addonItems->get($addonId);
                        ReservationAddon::create([
                            'tenant_id' => $property->tenant_id,
                            'property_id' => $property->id,
                            'reservation_id' => $reservation->id,
                            'catalog_item_id' => $item->id,
                            'code' => $item->code,
                            'name' => $item->name,
                            'pricing' => $item->online_pricing,
                            'unit_price_minor' => (int) $item->price_minor,
                            'guests' => $adults,
                            'apply_taxes' => (bool) $item->apply_taxes,
                        ]);
                    }

                    return $reservation;
                });
            } catch (\Throwable $e) {
                // The guest was created only for this booking (the reservation rolled back): do not
                // keep their name, email and phone without one.
                $guest->delete();

                if ($e instanceof PromoCodeUsedUp) {
                    return back()->withErrors(['promo_code' => self::promoMessage('used_up')])->withInput();
                }

                return back()->with('error', $e instanceof BookingConflictException
                    ? $e->getMessage()
                    : 'Reservasi tidak dapat dibuat. Silakan coba lagi atau hubungi properti.');
            }

            // 5. Room nights post at Night Audit like every other booking, so a cancelled or changed
            // stay never carries charges for nights it no longer has. The guest's total (with taxes)
            // is worked out from the locked nightly prices.
            $resRoom = $reservation->reservationRooms()->firstOrFail();

            $paymentTx = null;
            $grandTotalMinor = ReservationTotals::for($reservation)['total_minor'];
            $depositMinor = 0;
            if ($grandTotalMinor > 0) {
                $reservation->update(['estimated_total_minor' => $grandTotalMinor]);
                $depositMinor = $policyService->depositDueFor($reservation);
            }

            // 6. Collect what the booking's terms ask for now; the rest is settled at the property.
            if ($depositMinor > 0) {
                $folio = $folioService->getOrCreatePrimaryFolio($reservation);
                try {
                    $paymentTx = $paymentGateway->createInvoice(
                        property: $property,
                        provider: 'xendit',
                        amountMinor: $depositMinor,
                        currency: $property->currency_code ?: 'IDR',
                        folioId: $folio->id,
                        customer: [
                            'name' => trim($guest->first_name . ' ' . $guest->last_name),
                            'email' => $guest->email,
                        ]
                    );
                } catch (\Throwable $e) {
                    // Reservation is still secured; guest can retry or pay at front desk
                    session()->flash('error', 'Reservation confirmed, but payment link could not be generated: ' . $e->getMessage());
                }
            }

            // 7. Broadcast live Tape Chart update
            event(new TapeChartUpdated(
                tenantId: $property->tenant_id,
                propertyId: $property->id,
                action: 'direct_booking_created',
                fromRoomId: $allocatedRoomId,
                toRoomId: $allocatedRoomId,
                reservationRoomId: $resRoom->id,
                dates: $stayDates,
            ));

            $confirmationUrl = route('public.book.confirmation', [
                'propertyCode' => $property->code,
                'confirmationCode' => $reservation->confirmation_code,
            ]);

            if (! empty($guest->email)) {
                $reservation->setRelation('primaryGuest', $guest);
                Mail::to($guest->email)->send(new DirectBookingConfirmationMail(
                    property: $property,
                    reservation: $reservation,
                    totalMinor: max($grandTotalMinor, (int) $reservation->estimated_total_minor),
                    payment: $paymentTx,
                    confirmationUrl: $confirmationUrl,
                    depositMinor: $depositMinor,
                    policy: is_array($reservation->policy_snapshot) ? $reservation->policy_snapshot : null,
                ));
            }

            return redirect($confirmationUrl)
                ->with('success', "Reservation {$reservation->confirmation_code} confirmed.");
        });
    }

    public function confirmation(
        string $propertyCode,
        string $confirmationCode,
        TenantContext $tenantContext,
        BookingPolicyService $policyService
    ): Response {
        [$tenant, $property] = $this->resolveActivePublicProperty($propertyCode);

        return $tenantContext->runAs($tenant, function () use ($property, $confirmationCode, $policyService): Response {
            $reservation = Reservation::query()
                ->with(['primaryGuest', 'reservationRooms.roomType', 'reservationRooms.room'])
                ->where('property_id', $property->id)
                ->where('confirmation_code', $confirmationCode)
                ->firstOrFail();

            // Read-only: viewing the confirmation never opens a folio.
            $totals = ReservationTotals::for($reservation);
            $folioIds = Folio::query()->where('reservation_id', $reservation->id)->pluck('id');

            $latestTx = $folioIds->isEmpty() ? null : PaymentTransaction::withoutGlobalScopes()
                ->where('property_id', $property->id)
                ->whereIn('folio_id', $folioIds)
                ->latest('id')
                ->first();

            $resRoom = $reservation->reservationRooms->first();
            $balanceMinor = $totals['balance_minor'];

            return Inertia::render('Public/BookingConfirmation', [
                'property' => [
                    'name' => $property->name,
                    'code' => $property->code,
                    'currency_code' => $property->currency_code ?? 'IDR',
                    'timezone' => $property->timezone ?? 'Asia/Makassar',
                ],
                'booking' => [
                    'confirmation_code' => $reservation->confirmation_code,
                    'status' => $reservation->status,
                    'check_in_date' => $reservation->check_in_date->toDateString(),
                    'check_out_date' => $reservation->check_out_date->toDateString(),
                    'nights' => $reservation->check_in_date->diffInDays($reservation->check_out_date),
                    'guest_name' => trim($reservation->primaryGuest->first_name . ' ' . $reservation->primaryGuest->last_name),
                    'guest_email' => $reservation->primaryGuest->email,
                    'room_type' => $resRoom?->roomType?->name ?? '-',
                    'room_number' => $resRoom?->room?->room_number ?? 'Assigned at Check-in',
                    'charges_minor' => $totals['charges_minor'],
                    'taxes_minor' => $totals['taxes_minor'],
                    'total_minor' => $totals['total_minor'],
                    'paid_minor' => max(0, $totals['paid_minor']),
                    'balance_minor' => $balanceMinor,
                    'is_paid' => $balanceMinor <= 0 && $totals['total_minor'] > 0,
                    'deposit_minor' => $policyService->depositDueFor($reservation),
                    'addons' => ReservationAddon::summariesFor($reservation),
                ],
                'policy' => is_array($reservation->policy_snapshot)
                    ? array_intersect_key($reservation->policy_snapshot, array_flip(BookingPolicy::PUBLIC_FIELDS))
                    : null,
                'payment' => $latestTx ? [
                    'provider' => $latestTx->provider,
                    'external_reference' => $latestTx->external_reference,
                    'status' => $latestTx->status,
                    'amount_minor' => (int) $latestTx->amount_minor,
                    'checkout_url' => $latestTx->checkout_url,
                    'expires_at' => LocalTime::format($latestTx->expires_at, $property),
                    'paid_at' => LocalTime::format($latestTx->paid_at, $property),
                ] : null,
            ]);
        });
    }

    /** What the guest is told when a promo code cannot be used. */
    private static function promoMessage(string $reason): string
    {
        return match ($reason) {
            'not_found' => 'This promo code is not valid.',
            'inactive', 'expired' => 'This promo code has ended.',
            'scheduled' => 'This promo code is not available yet.',
            'used_up' => 'This promo code has been fully used.',
            'stay_dates' => 'This promo code is not valid for these arrival dates.',
            'min_nights' => 'This promo code needs a longer stay.',
            'rate_plan' => 'This promo code does not apply to the selected rate.',
            default => 'This promo code cannot be used for this booking.',
        };
    }

    /**
     * @return array{0: Tenant, 1: Property}
     */
    private function resolveActivePublicProperty(string $propertyCode): array
    {
        $property = Property::findByPublicCode($propertyCode);

        abort_if(! $property, 404, 'Property not found.');

        $tenant = Tenant::query()
            ->where('id', $property->tenant_id)
            ->where('status', 'active')
            ->first();

        abort_if(! $tenant, 404, 'Property booking engine is currently unavailable.');

        return [$tenant, $property];
    }
}

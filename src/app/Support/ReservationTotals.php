<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\CatalogItem;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Reservation;
use App\Models\ReservationAddon;
use App\Models\ReservationRoom;
use App\Models\ReservationRoomRate;
use App\Models\TaxRule;
use App\Services\Booking\AddonPricing;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Finance\TaxCalculatorService;

/**
 * What a stay costs and what is still owed, at any point of its life. Room nights reach the folio
 * only at Night Audit, so before (and during) the stay the nights not yet posted are projected
 * from their locked nightly prices with the property's current taxes. Extras booked with the stay
 * (C8.2c) are projected the same way until Night Audit posts them. Posted entries (charges, fees,
 * payments) count as they are. A cancelled or no-show stay projects nothing.
 */
final class ReservationTotals
{
    /** Entry types that are taxes or service charge lines. */
    private const TAX_TYPES = TaxRule::KINDS;

    /**
     * @return array{charges_minor: int, taxes_minor: int, total_minor: int, paid_minor: int, balance_minor: int}
     */
    public static function for(Reservation $reservation): array
    {
        $folioIds = Folio::withoutGlobalScopes()->where('reservation_id', $reservation->id)->pluck('id');
        $entries = $folioIds->isEmpty()
            ? collect()
            : FolioEntry::withoutGlobalScopes()->whereIn('folio_id', $folioIds)
                ->get(['id', 'entry_type', 'amount_minor', 'idempotency_key', 'reversed_entry_id']);

        // A reversed payment or refund is money that did not move: its reversal sits on the payment
        // side with it, never among the charges.
        $types = $entries->pluck('entry_type', 'id');
        $isPaymentSide = fn (FolioEntry $entry): bool => FolioEntry::isPaymentSide(
            (string) $entry->entry_type,
            $entry->reversed_entry_id !== null ? ($types[$entry->reversed_entry_id] ?? null) : null,
        );
        $payments = $entries->filter($isPaymentSide);
        $charges = $entries->reject($isPaymentSide);
        $postedTaxes = (int) $charges->whereIn('entry_type', self::TAX_TYPES)->sum('amount_minor');
        $postedCharges = (int) $charges->sum('amount_minor') - $postedTaxes;
        $postedKeys = $entries->pluck('idempotency_key')->filter()->flip();

        [$projectedNet, $projectedTaxes] = self::projectUnpostedNights($reservation, $postedKeys->all());
        [$addonNet, $addonTaxes] = self::projectUnpostedAddons($reservation, $postedKeys->all());
        $projectedNet += $addonNet;
        $projectedTaxes += $addonTaxes;

        $chargesMinor = $postedCharges + $projectedNet;
        $taxesMinor = $postedTaxes + $projectedTaxes;

        return [
            'charges_minor' => $chargesMinor,
            'taxes_minor' => $taxesMinor,
            'total_minor' => $chargesMinor + $taxesMinor,
            'paid_minor' => -(int) $payments->sum('amount_minor'),
            'balance_minor' => (int) $entries->sum('amount_minor') + $projectedNet + $projectedTaxes,
        ];
    }

    /**
     * @param  array<string, int>  $postedKeys  idempotency keys already on the folios
     * @return array{0: int, 1: int} net and taxes of the nights still to be posted
     */
    private static function projectUnpostedNights(Reservation $reservation, array $postedKeys): array
    {
        if (! in_array($reservation->status, ['confirmed', 'checked_in'], true)) {
            return [0, 0];
        }

        $rules = TaxRule::forCharge((int) $reservation->property_id, TaxRule::CATEGORY_ROOM, $reservation->source);
        $calculator = app(TaxCalculatorService::class);
        $horizon = app(InventoryHorizonService::class);

        $net = 0;
        $taxes = 0;
        $rooms = ReservationRoom::withoutGlobalScopes()
            ->with('roomType')
            ->where('reservation_id', $reservation->id)
            ->where('status', 'active')
            ->get();

        foreach ($rooms as $room) {
            $rates = ReservationRoomRate::withoutGlobalScopes()
                ->where('reservation_room_id', $room->id)
                ->get()
                ->mapWithKeys(fn (ReservationRoomRate $rate): array => [$rate->stay_date->toDateString() => (int) $rate->rate_minor]);

            foreach ($horizon->expandNights($room->check_in_date, $room->check_out_date) as $date) {
                // Same key Night Audit posts under, so a night is never counted twice.
                if (isset($postedKeys["night:{$room->id}:{$date}:room"])) {
                    continue;
                }
                $calc = $calculator->calculate($rates[$date] ?? (int) ($room->roomType?->base_rate_minor ?? 0), $rules);
                $net += (int) $calc['net_minor'];
                $taxes += (int) $calc['total_minor'] - (int) $calc['net_minor'];
            }
        }

        return [$net, $taxes];
    }

    /**
     * Extras booked with the stay whose nights Night Audit has not posted yet.
     *
     * @param  array<string, int>  $postedKeys  idempotency keys already on the folios
     * @return array{0: int, 1: int}
     */
    private static function projectUnpostedAddons(Reservation $reservation, array $postedKeys): array
    {
        if (! in_array($reservation->status, ['confirmed', 'checked_in'], true)) {
            return [0, 0];
        }

        $addons = ReservationAddon::withoutGlobalScopes()->where('reservation_id', $reservation->id)->get();
        if ($addons->isEmpty()) {
            return [0, 0];
        }

        // Each extra is taxed by the rules that cover its catalog category, as Night Audit posts it.
        $rulesByCategory = [];
        $pricing = app(AddonPricing::class);
        $stayDates = app(InventoryHorizonService::class)->expandNights($reservation->check_in_date, $reservation->check_out_date);

        $net = 0;
        $taxes = 0;
        foreach ($addons as $addon) {
            foreach ($addon->schedule($stayDates) as $date => $quantity) {
                // Same key Night Audit posts under, so an extra is never counted twice.
                if (isset($postedKeys[$addon->postingKey($date)])) {
                    continue;
                }
                $category = (string) ($addon->catalog_item_id === null ? 'other'
                    : (CatalogItem::withoutGlobalScopes()->whereKey($addon->catalog_item_id)->value('category') ?? 'other'));
                $rulesByCategory[$category] ??= TaxRule::forCharge((int) $reservation->property_id, $category);
                $charge = $pricing->charge((int) $addon->unit_price_minor * $quantity, (bool) $addon->apply_taxes, $rulesByCategory[$category]);
                $net += $charge['net_minor'];
                $taxes += $charge['taxes_minor'];
            }
        }

        return [$net, $taxes];
    }
}

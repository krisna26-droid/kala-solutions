<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\BookingPolicy;
use App\Models\Folio;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationAddon;
use App\Services\Booking\BookingPolicyService;

/**
 * What a guest may see about their own booking: on the confirmation page and on the signed
 * "manage booking" page (C8.4). Read-only: building it never opens a folio.
 */
final class PublicBookingSummary
{
    /**
     * @return array{property: array<string, string>, booking: array<string, mixed>, policy: ?array<string, mixed>, payment: ?array<string, mixed>}
     */
    public static function for(Property $property, Reservation $reservation): array
    {
        $reservation->loadMissing(['primaryGuest', 'reservationRooms.roomType', 'reservationRooms.room']);

        $totals = ReservationTotals::for($reservation);
        $folioIds = Folio::query()->where('reservation_id', $reservation->id)->pluck('id');

        $latestTx = $folioIds->isEmpty() ? null : PaymentTransaction::withoutGlobalScopes()
            ->where('property_id', $property->id)
            ->whereIn('folio_id', $folioIds)
            ->latest('id')
            ->first();

        $resRoom = $reservation->reservationRooms->first();
        $balanceMinor = $totals['balance_minor'];

        return [
            'property' => [
                'name' => $property->name,
                'code' => $property->code,
                'currency_code' => $property->currency_code ?? 'IDR',
                'timezone' => $property->timezone ?? 'Asia/Makassar',
                'stay_rules' => $property->stayRules(),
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
                'deposit_minor' => app(BookingPolicyService::class)->depositDueFor($reservation),
                'addons' => ReservationAddon::summariesFor($reservation),
                'promo' => is_array($reservation->promo_snapshot) ? [
                    'code' => $reservation->promo_snapshot['code'] ?? null,
                    'name' => $reservation->promo_snapshot['name'] ?? null,
                    'discount_minor' => (int) ($reservation->promo_snapshot['discount_minor'] ?? 0),
                ] : null,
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
        ];
    }
}

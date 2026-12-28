<?php

declare(strict_types=1);

namespace App\Services\Booking;

use App\Models\Reservation;
use Carbon\CarbonImmutable;

/**
 * When a stay may change rooms, wherever the move starts (the reservation page or the tape chart):
 * a confirmed booking any time, a guest in house only on the arrival day, nothing once closed.
 */
final class RoomMoveRules
{
    public static function allows(Reservation $reservation, CarbonImmutable $businessDate): bool
    {
        return $reservation->status === 'confirmed'
            || ($reservation->status === 'checked_in'
                && CarbonImmutable::parse($reservation->check_in_date)->startOfDay()->equalTo($businessDate->startOfDay()));
    }

    public static function refusal(Reservation $reservation): string
    {
        return $reservation->status === 'checked_in'
            ? __('errors.move_mid_stay')
            : __('errors.move_not_allowed');
    }
}

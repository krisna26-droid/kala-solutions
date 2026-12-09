<?php

declare(strict_types=1);

namespace App\Services\Booking;

use App\Models\Reservation;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Works out cancellation and no-show fees from the terms copied onto a booking.
 * Bookings without terms (made before any policy existed, or sold by a channel) owe nothing here.
 *
 * Fees are room revenue only (no tax lines) and never exceed the booked room total.
 * "First night" uses the average nightly price of the booking, so a stay repriced or kept
 * at an agreed rate is never charged more than what the guest agreed to.
 */
final class BookingPolicyService
{
    /** @return array{amount_minor: int, free: bool, days_before_arrival: int} */
    public function cancellationFee(Reservation $reservation, CarbonInterface $businessDate): array
    {
        $daysBefore = (int) CarbonImmutable::parse($businessDate->toDateString())
            ->diffInDays(CarbonImmutable::parse($reservation->check_in_date->toDateString()), false);

        $terms = $reservation->policy_snapshot;
        if (! is_array($terms)) {
            return ['amount_minor' => 0, 'free' => true, 'days_before_arrival' => $daysBefore];
        }

        $freeDays = $terms['free_cancellation_days'] ?? null;
        if ($freeDays !== null && $daysBefore >= (int) $freeDays) {
            return ['amount_minor' => 0, 'free' => true, 'days_before_arrival' => $daysBefore];
        }

        $amount = $this->penalty(
            (string) ($terms['cancellation_penalty_type'] ?? 'none'),
            $terms['cancellation_penalty_percent'] ?? null,
            $reservation,
        );

        return ['amount_minor' => $amount, 'free' => $amount === 0, 'days_before_arrival' => $daysBefore];
    }

    public function noShowFee(Reservation $reservation): int
    {
        $terms = $reservation->policy_snapshot;
        if (! is_array($terms)) {
            return 0;
        }

        return $this->penalty(
            (string) ($terms['no_show_penalty_type'] ?? 'none'),
            $terms['no_show_penalty_percent'] ?? null,
            $reservation,
        );
    }

    /**
     * Amount the guest pays when booking. Terms without deposit fields (or no terms at all) keep the
     * original behaviour of collecting the whole stay.
     *
     * @param  array<string, mixed>|null  $terms
     */
    public function depositDue(?array $terms, int $totalMinor, int $nights): int
    {
        if (! is_array($terms)) {
            return max(0, $totalMinor);
        }

        return $this->amountFor(
            (string) ($terms['deposit_type'] ?? 'full_stay'),
            $terms['deposit_percent'] ?? null,
            $totalMinor,
            $nights,
        );
    }

    public function depositDueFor(Reservation $reservation): int
    {
        return $this->depositDue(
            is_array($reservation->policy_snapshot) ? $reservation->policy_snapshot : null,
            (int) $reservation->estimated_total_minor,
            (int) $reservation->check_in_date->diffInDays($reservation->check_out_date),
        );
    }

    /** One rule for fees and deposits: none, average first night, percentage or the whole stay. */
    public function amountFor(string $type, mixed $percent, int $totalMinor, int $nights): int
    {
        $total = max(0, $totalMinor);
        $nights = max(1, $nights);

        $amount = match ($type) {
            'first_night' => intdiv($total, $nights),
            'percent' => intdiv($total * max(0, min(100, (int) $percent)) + 50, 100),
            'full_stay' => $total,
            default => 0,
        };

        return min($amount, $total);
    }

    private function penalty(string $type, mixed $percent, Reservation $reservation): int
    {
        return $this->amountFor(
            $type,
            $percent,
            (int) $reservation->estimated_total_minor,
            (int) $reservation->check_in_date->diffInDays($reservation->check_out_date),
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Mail\DirectBookingConfirmationMail;
use App\Models\GuestEmail;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Guests\GuestMailer;
use App\Services\Payments\PaymentLinkCanceller;
use App\Support\ReservationTotals;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The emails a reservation's guest received, and sending the confirmation again from the desk. */
class GuestEmailController extends Controller
{
    private const CONFIRMABLE = ['confirmed', 'checked_in'];

    /** @return array<int, array<string, mixed>> */
    public static function forReservation(Reservation $reservation, Property $property): array
    {
        $emails = GuestEmail::query()
            ->where('property_id', $property->id)
            ->where('reservation_id', $reservation->id)
            ->latest('id')
            ->limit(50)
            ->get();
        $senders = User::query()->whereIn('id', $emails->pluck('sent_by')->filter()->unique())->pluck('name', 'id');
        $timezone = $property->timezone ?: 'Asia/Makassar';

        return $emails->map(fn (GuestEmail $email): array => [
            'id' => $email->id,
            'kind' => $email->kind,
            'recipient' => $email->recipient,
            'subject' => $email->subject,
            'status' => $email->status,
            'error' => $email->error,
            'sent_by' => $email->sent_by ? ($senders[$email->sent_by] ?? null) : null,
            'sent_at' => $email->created_at?->setTimezone($timezone)->format('Y-m-d H:i'),
        ])->values()->all();
    }

    public static function canSendConfirmation(Reservation $reservation): bool
    {
        return in_array($reservation->status, self::CONFIRMABLE, true) && filled($reservation->primaryGuest?->email);
    }

    public function sendConfirmation(int $reservation, Request $request, GuestMailer $mailer, PaymentLinkCanceller $links): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Reservation::query()->where('property_id', $property->id)->with('primaryGuest')->findOrFail($reservation);

        if (! in_array($model->status, self::CONFIRMABLE, true)) {
            return back()->withErrors(['email' => __('errors.confirmation_only_live')]);
        }

        $email = (string) $model->primaryGuest?->email;
        if ($email === '') {
            return back()->withErrors(['email' => __('errors.guest_has_no_email')]);
        }

        $totals = ReservationTotals::for($model);
        $link = $links->latestOpenLink($model);

        $log = $mailer->send($property, $model, $email, 'confirmation', new DirectBookingConfirmationMail(
            property: $property,
            reservation: $model,
            totalMinor: (int) $totals['total_minor'],
            payment: $link,
            confirmationUrl: route('public.book.confirmation', [
                'propertyCode' => $property->code,
                'confirmationCode' => $model->confirmation_code,
            ]),
            depositMinor: $link ? (int) $link->amount_minor : 0,
            policy: is_array($model->policy_snapshot) ? $model->policy_snapshot : null,
            manageUrl: GuestBookingController::manageUrl($property, $model),
            paidMinor: max(0, (int) $totals['paid_minor']),
        ), (int) $request->user()->id);

        return match ($log->status) {
            GuestEmail::STATUS_FAILED => back()->withErrors(['email' => __('errors.email_not_sent', ['error' => $log->error])]),
            GuestEmail::STATUS_LOG_ONLY => back()->with('success', __('flash.email_log_only', ['email' => $email])),
            default => back()->with('success', __('flash.confirmation_sent', ['email' => $email])),
        };
    }
}

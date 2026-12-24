<?php

declare(strict_types=1);

namespace App\Services\Guests;

use App\Models\GuestEmail;
use App\Models\Property;
use App\Models\Reservation;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Sends an email to a guest and writes it down. A mail server that refuses is recorded as failed
 * and never thrown back at the caller, so a booking, cancellation or check-out that already
 * happened is never undone by an email.
 */
class GuestMailer
{
    public function send(
        Property $property,
        ?Reservation $reservation,
        string $recipient,
        string $kind,
        Mailable $mail,
        ?int $sentBy = null,
    ): GuestEmail {
        $status = config('mail.default') === 'log' ? GuestEmail::STATUS_LOG_ONLY : GuestEmail::STATUS_SENT;
        $error = null;

        try {
            Mail::to($recipient)->send($mail);
        } catch (\Throwable $e) {
            $status = GuestEmail::STATUS_FAILED;
            $error = Str::limit($e->getMessage(), 480);
            Log::warning('Guest email failed', [
                'kind' => $kind,
                'reservation_id' => $reservation?->id,
                'error' => $e->getMessage(),
            ]);
        }

        return GuestEmail::withoutGlobalScopes()->create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'reservation_id' => $reservation?->id,
            'guest_id' => $reservation?->primary_guest_id,
            'kind' => $kind,
            'recipient' => Str::limit($recipient, 185, ''),
            'subject' => Str::limit((string) ($mail->envelope()->subject ?? ''), 250),
            'status' => $status,
            'error' => $error,
            'sent_by' => $sentBy,
        ]);
    }
}

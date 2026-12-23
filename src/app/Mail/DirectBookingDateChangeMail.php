<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Property;
use App\Models\Reservation;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** C8.4 step 3: sent to the guest after they move their booking to other dates online. */
class DirectBookingDateChangeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Property $property,
        /** The booking with its new dates. */
        public readonly Reservation $reservation,
        public readonly string $previousCheckIn,
        public readonly string $previousCheckOut,
        public readonly int $totalMinor,
        public readonly int $paidMinor,
        /** Deposit for the new total not yet covered by payments. */
        public readonly int $payNowMinor,
        public readonly ?string $paymentUrl = null,
        public readonly ?string $freeUntil = null,
        public readonly string $manageUrl = '',
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "New Dates for Booking {$this->reservation->confirmation_code} - {$this->property->name}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.direct-booking-date-change',
            text: 'emails.direct-booking-date-change-text',
        );
    }
}

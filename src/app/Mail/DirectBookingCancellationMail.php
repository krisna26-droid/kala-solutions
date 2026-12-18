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

/** C8.4: sent to the guest after they cancel their booking online. */
class DirectBookingCancellationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Property $property,
        public readonly Reservation $reservation,
        /** Cancellation fee posted under the booking's terms. */
        public readonly int $feeMinor,
        public readonly int $paidMinor,
        /** Paid beyond the fee: the property returns it. */
        public readonly int $refundDueMinor,
        /** Fee not yet covered by payments. */
        public readonly int $owedMinor,
        public readonly string $manageUrl = '',
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Booking Cancelled {$this->reservation->confirmation_code} - {$this->property->name}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.direct-booking-cancellation',
            text: 'emails.direct-booking-cancellation-text',
        );
    }
}

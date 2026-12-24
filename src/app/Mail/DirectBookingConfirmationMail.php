<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Reservation;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class DirectBookingConfirmationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Property $property,
        public readonly Reservation $reservation,
        public readonly int $totalMinor,
        public readonly ?PaymentTransaction $payment = null,
        public readonly string $confirmationUrl = '',
        public readonly int $depositMinor = 0,
        /** Terms copied onto the booking, or null when none apply. */
        public readonly ?array $policy = null,
        /** C8.4: signed link where the guest manages the booking. */
        public readonly string $manageUrl = '',
        /** Paid so far, when known (a confirmation sent again by staff); null on a new booking. */
        public readonly ?int $paidMinor = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Booking Confirmation {$this->reservation->confirmation_code} - {$this->property->name}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.direct-booking-confirmation',
            text: 'emails.direct-booking-confirmation-text',
        );
    }
}

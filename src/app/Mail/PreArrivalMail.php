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

/** C9.2: the property's note a few days before the guest arrives. */
class PreArrivalMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Property $property,
        public readonly Reservation $reservation,
        public readonly ?string $note,
        public readonly string $manageUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "See you soon at {$this->property->name} - {$this->reservation->confirmation_code}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.pre-arrival',
            text: 'emails.pre-arrival-text',
        );
    }
}

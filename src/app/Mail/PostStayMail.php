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

/** C9.2: the property's thank-you after the guest has left. */
class PostStayMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Property $property,
        public readonly Reservation $reservation,
        public readonly ?string $note,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Thank you for staying at {$this->property->name}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.post-stay',
            text: 'emails.post-stay-text',
        );
    }
}

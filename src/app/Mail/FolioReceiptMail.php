<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Folio;
use App\Support\FolioInvoiceData;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The guest's folio receipt, sent at check-out on request.
 * The invoice data is read when the mail is built, inside the tenant's request, so rendering it
 * later (mail fakes, a mail log, a future queue) never needs a tenant context of its own.
 */
class FolioReceiptMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @var array<string, mixed> */
    public readonly array $invoice;

    public function __construct(public readonly Folio $folio)
    {
        $this->invoice = FolioInvoiceData::for($folio);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Receipt {$this->folio->folio_number} - {$this->invoice['property']->name}");
    }

    public function content(): Content
    {
        // The same document as on screen, without the print button.
        return new Content(view: 'invoices.folio', with: $this->invoice + ['forEmail' => true]);
    }
}

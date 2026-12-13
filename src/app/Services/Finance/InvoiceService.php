<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\AuditLog;
use App\Models\Folio;
use App\Models\Invoice;
use App\Models\Property;
use App\Support\FolioInvoiceData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** C4.4: issues and voids invoices. Numbers run per property and business-date year, never reused. */
final class InvoiceService
{
    /**
     * @param  array{type: 'guest'|'company', name?: ?string, address?: ?string, tax_id?: ?string, email?: ?string}  $billTo
     */
    public function issue(Folio $folio, array $billTo, int $actorId): Invoice
    {
        return DB::transaction(function () use ($folio, $billTo, $actorId): Invoice {
            // The property row serialises numbering: two issues at once cannot take the same number.
            $property = Property::query()->whereKey($folio->property_id)->lockForUpdate()->firstOrFail();

            $live = Invoice::query()
                ->where('folio_id', $folio->id)
                ->where('status', Invoice::STATUS_ISSUED)
                ->first();
            if ($live !== null) {
                throw new InvoiceStateException("Folio ini sudah punya invoice {$live->number}. Batalkan dulu bila perlu diterbitkan ulang.");
            }

            $year = CarbonImmutable::parse($property->current_business_date ?? now($property->timezone ?: 'UTC'))->year;
            $sequence = (int) Invoice::query()->where('property_id', $property->id)->where('year', $year)->max('sequence') + 1;
            $number = sprintf('INV-%s-%d-%05d', $property->code, $year, $sequence);
            $issuedAt = now();

            $document = FolioInvoiceData::document($folio->fresh(), $property);
            if ($billTo['type'] === 'company') {
                $document['bill_to'] = [
                    'name' => $billTo['name'],
                    'address' => $billTo['address'] ?? null,
                    'tax_id' => $billTo['tax_id'] ?? null,
                    'email' => $billTo['email'] ?? null,
                ];
            }
            // An issued invoice is always an invoice, whatever the folio's state, and says when.
            $document['kind'] = 'invoice';
            $document['number'] = $number;
            $document['issued_at'] = $issuedAt->copy()->setTimezone($property->timezone ?: 'UTC')->format('d/m/Y H:i');

            $invoice = Invoice::create([
                'tenant_id' => $folio->tenant_id,
                'property_id' => $property->id,
                'folio_id' => $folio->id,
                'year' => $year,
                'sequence' => $sequence,
                'number' => $number,
                'status' => Invoice::STATUS_ISSUED,
                'bill_to_type' => $billTo['type'],
                'bill_to_name' => $document['bill_to']['name'],
                'bill_to_address' => $document['bill_to']['address'],
                'bill_to_tax_id' => $document['bill_to']['tax_id'],
                'bill_to_email' => $document['bill_to']['email'],
                'currency_code' => $folio->currency_code,
                'total_minor' => $document['totals']['charges'],
                'paid_minor' => $document['totals']['payments'],
                'balance_minor' => $document['totals']['balance'],
                'document' => $document,
                'issued_at' => $issuedAt,
                'issued_by_user_id' => $actorId,
            ]);

            AuditLog::create([
                'tenant_id' => $folio->tenant_id,
                'actor_id' => $actorId,
                'action' => 'invoice.issued',
                'auditable_type' => Invoice::class,
                'auditable_id' => $invoice->id,
                'metadata' => ['number' => $number, 'folio_id' => $folio->id, 'bill_to' => $billTo['type'], 'total_minor' => $invoice->total_minor],
            ]);

            return $invoice;
        });
    }

    public function void(Invoice $invoice, string $reason, int $actorId): Invoice
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new \InvalidArgumentException('Alasan pembatalan wajib diisi.');
        }

        return DB::transaction(function () use ($invoice, $reason, $actorId): Invoice {
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($locked->isVoid()) {
                throw new InvoiceStateException("Invoice {$locked->number} sudah dibatalkan.");
            }

            $locked->update([
                'status' => Invoice::STATUS_VOID,
                'voided_at' => now(),
                'voided_by_user_id' => $actorId,
                'void_reason' => $reason,
            ]);

            AuditLog::create([
                'tenant_id' => $locked->tenant_id,
                'actor_id' => $actorId,
                'action' => 'invoice.voided',
                'auditable_type' => Invoice::class,
                'auditable_id' => $locked->id,
                'metadata' => ['number' => $locked->number, 'reason' => $reason],
            ]);

            return $locked;
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Support;

use App\Http\Controllers\BillingIdentityController;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Property;

/**
 * The printable folio document (invoice or receipt) as plain data, shared by the screen, the front
 * desk, email and issued invoices. Plain arrays so an issued invoice can store it unchanged (C4.4).
 */
final class FolioInvoiceData
{
    /** Line types in words a guest reads (Indonesian / English). */
    private const TYPE_LABELS = [
        'room_charge' => 'Kamar / Room',
        'addon' => 'Tambahan / Extra',
        'service_charge' => 'Service charge',
        'tax' => 'Pajak / Tax',
        'discount' => 'Diskon / Discount',
        'payment_cash' => 'Pembayaran tunai / Cash payment',
        'payment_edc' => 'Pembayaran EDC / Card payment',
        'payment_online' => 'Pembayaran online / Online payment',
        'payment_transfer' => 'Pembayaran transfer bank / Bank transfer',
        'payment_ota' => 'Dibayar lewat OTA / Paid via OTA',
        'refund_cash' => 'Pengembalian tunai / Cash refund',
        'refund_edc' => 'Pengembalian EDC / Card refund',
        'refund_transfer' => 'Pengembalian transfer / Transfer refund',
        'payment_prior' => 'Pembayaran sebelumnya / Earlier payment',
        'write_off' => 'Hapus buku / Written off',
        'refund_online' => 'Pengembalian online / Online refund',
        'reversal' => 'Pembatalan / Reversal',
        'transfer_in' => 'Pindahan masuk / Transfer in',
        'transfer_out' => 'Pindahan keluar / Transfer out',
    ];

    /**
     * View data for the live folio document.
     *
     * @return array{property: Property, doc: array<string, mixed>, logoDataUri: ?string}
     */
    public static function for(Folio $folio): array
    {
        $property = Property::query()->findOrFail($folio->property_id);

        return [
            'property' => $property,
            'doc' => self::document($folio, $property),
            'logoDataUri' => BillingIdentityController::logoDataUri($property),
        ];
    }

    /** @return array<string, mixed> */
    public static function document(Folio $folio, Property $property): array
    {
        $folio->loadMissing(['reservation.primaryGuest', 'reservation.reservationRooms.room', 'houseAccount', 'entries']);
        $reservation = $folio->reservation;
        $guest = $reservation?->primaryGuest;

        // Room charges arrive with the night audit, after charges and payments of later days,
        // so list by business date (then posting order) rather than by id.
        $entries = $folio->entries->sortBy([['business_date', 'asc'], ['id', 'asc']])->values();
        $totals = FolioEntry::totals($folio->entries);
        $balance = $folio->balanceMinor();

        // Service charge and tax per kind, net of discounts and reversals of those lines.
        $byId = $folio->entries->keyBy('id');
        $taxSummary = [];
        foreach ($folio->entries as $entry) {
            $type = $entry->entry_type;
            if ($type === 'reversal' && $entry->reversed_entry_id !== null) {
                $type = $byId->get($entry->reversed_entry_id)?->entry_type ?? $type;
            }
            if (in_array($type, ['service_charge', 'tax'], true)) {
                $taxSummary[$type] = ($taxSummary[$type] ?? 0) + (int) $entry->amount_minor;
            }
        }

        return [
            // A closed folio with nothing left to pay is a receipt; anything else is an invoice.
            'kind' => $folio->status === 'closed' && $balance <= 0 ? 'receipt' : 'invoice',
            'folio_number' => $folio->folio_number,
            'currency' => $folio->currency_code,
            'issuer' => [
                'name' => $property->legal_name ?: $property->name,
                'trade_name' => $property->legal_name && $property->legal_name !== $property->name ? $property->name : null,
                'address' => $property->address,
                'phone' => $property->phone,
                'email' => $property->billing_email,
                'tax_id' => $property->tax_id,
                'footer' => $property->invoice_footer,
                'code' => $property->code,
            ],
            'bill_to' => [
                // A house account bills under its own name.
                'name' => $reservation === null
                    ? (string) $folio->houseAccount?->name
                    : trim(($guest?->first_name ?? '') . ' ' . ($guest?->last_name ?? '')),
                'address' => null,
                'tax_id' => null,
                'email' => $guest?->email,
            ],
            'reservation' => $reservation === null ? null : [
                'code' => $reservation->confirmation_code,
                'check_in' => $reservation->check_in_date->format('d/m/Y'),
                'check_out' => $reservation->check_out_date->format('d/m/Y'),
                'rooms' => $reservation->reservationRooms->map(fn ($rr) => $rr->room?->room_number)->filter()->unique()->implode(', '),
            ],
            'lines' => $entries->map(fn (FolioEntry $e): array => [
                'date' => $e->business_date->format('d/m/Y'),
                'description' => (string) $e->description,
                'label' => self::label($e->entry_type),
                'amount_minor' => (int) $e->amount_minor,
            ])->all(),
            'tax_summary' => collect($taxSummary)
                ->filter()
                ->map(fn (int $amount, string $kind): array => ['label' => self::label($kind), 'amount_minor' => $amount])
                ->values()
                ->all(),
            'totals' => ['charges' => $totals['charges'], 'payments' => $totals['payments'], 'balance' => $balance],
            'timezone' => $property->timezone ?: 'UTC',
        ];
    }

    public static function label(string $entryType): string
    {
        return self::TYPE_LABELS[$entryType] ?? ucfirst(str_replace('_', ' ', $entryType));
    }
}

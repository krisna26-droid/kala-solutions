<?php

declare(strict_types=1);

namespace App\Support;

use App\Http\Controllers\BillingIdentityController;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Property;

/** View data for the printable folio invoice / receipt, shared by the screen, the front desk and email. */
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
        'refund_cash' => 'Pengembalian tunai / Cash refund',
        'refund_edc' => 'Pengembalian EDC / Card refund',
        'refund_transfer' => 'Pengembalian transfer / Transfer refund',
        'refund_online' => 'Pengembalian online / Online refund',
        'reversal' => 'Pembatalan / Reversal',
        'transfer_in' => 'Pindahan masuk / Transfer in',
        'transfer_out' => 'Pindahan keluar / Transfer out',
    ];

    /** @return array<string, mixed> */
    public static function for(Folio $folio): array
    {
        $folio->loadMissing(['reservation.primaryGuest', 'reservation.reservationRooms.room', 'entries']);
        $property = Property::query()->findOrFail($folio->property_id);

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
            'property' => $property,
            'folio' => $folio,
            'reservation' => $folio->reservation,
            'guest' => $folio->reservation->primaryGuest,
            'entries' => $entries,
            'typeLabels' => self::TYPE_LABELS,
            'totalCharges' => $totals['charges'],
            'totalPayments' => $totals['payments'],
            'balanceMinor' => $balance,
            'taxSummary' => array_filter($taxSummary),
            // A closed folio with nothing left to pay is a receipt; anything else is an invoice.
            'isReceipt' => $folio->status === 'closed' && $balance <= 0,
            'logoDataUri' => BillingIdentityController::logoDataUri($property),
        ];
    }

    public static function label(string $entryType): string
    {
        return self::TYPE_LABELS[$entryType] ?? ucfirst(str_replace('_', ' ', $entryType));
    }
}

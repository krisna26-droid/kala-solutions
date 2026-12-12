<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Property;

/** View data for the printable folio invoice / receipt, shared by the screen, the front desk and email. */
final class FolioInvoiceData
{
    /** @return array<string, mixed> */
    public static function for(Folio $folio): array
    {
        $folio->loadMissing(['reservation.primaryGuest', 'reservation.reservationRooms.room', 'entries']);
        $property = Property::query()->findOrFail($folio->property_id);

        return [
            'property' => $property,
            'folio' => $folio,
            'reservation' => $folio->reservation,
            'guest' => $folio->reservation->primaryGuest,
            // Room charges arrive with the night audit, after charges and payments of later days,
            // so list by business date (then posting order) rather than by id.
            'entries' => $folio->entries->sortBy([['business_date', 'asc'], ['id', 'asc']])->values(),
            // Discounts and moved or reversed charges lower the charges; they are not payments.
            'totalCharges' => FolioEntry::totals($folio->entries)['charges'],
            'totalPayments' => FolioEntry::totals($folio->entries)['payments'],
            'balanceMinor' => $folio->balanceMinor(),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Guests;

use App\Models\Guest;
use App\Models\GuestDocument;
use App\Models\Reservation;
use App\Models\ReservationGuest;
use Illuminate\Support\Facades\DB;

/**
 * C5.3b: folds a duplicate guest profile into the profile being kept, then removes the duplicate.
 *
 * Everything that points at the duplicate moves first (stays it booked, its rows as an accompanying
 * guest, its identity documents), because guest_documents cascade on delete and would otherwise be
 * lost silently. The kept profile keeps what it has; blanks are filled from the duplicate. Nothing
 * that warns staff is dropped: VIP and the blacklist carry over and preferences are joined. Identity
 * details move only as a set (type, country and number), and only when the kept profile has none.
 */
class GuestMergeService
{
    private const CONTACT_FIELDS = ['email', 'phone', 'nationality_code'];

    private const PREFERENCES_MAX = 1000;

    /**
     * @return array{reservations_moved: int, companion_rows_moved: int, companion_rows_dropped: int, documents_moved: int, filled_fields: list<string>}
     */
    public function merge(Guest $keep, Guest $duplicate): array
    {
        return DB::transaction(function () use ($keep, $duplicate): array {
            // Lock both profiles in id order so two merges of the same pair cannot cross.
            $locked = Guest::query()->whereKey([$keep->id, $duplicate->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $keep = $locked->get($keep->id) ?? throw new \DomainException(__('errors.guest_profile_not_found'));
            $duplicate = $locked->get($duplicate->id) ?? throw new \DomainException(__('errors.duplicate_profile_not_found'));

            $reservationsMoved = Reservation::query()
                ->where('tenant_id', $keep->tenant_id)
                ->where('primary_guest_id', $duplicate->id)
                ->update(['primary_guest_id' => $keep->id]);

            // One row per guest per reservation: where both are on a stay, keep one row and carry
            // over "booker" if the duplicate was the booker.
            $companionMoved = 0;
            $companionDropped = 0;
            $rows = ReservationGuest::query()->where('tenant_id', $keep->tenant_id)->where('guest_id', $duplicate->id)->get();
            foreach ($rows as $row) {
                $existing = ReservationGuest::query()
                    ->where('reservation_id', $row->reservation_id)
                    ->where('guest_id', $keep->id)
                    ->first();
                if ($existing !== null) {
                    if ($row->is_primary && ! $existing->is_primary) {
                        $existing->forceFill(['is_primary' => true])->save();
                    }
                    $row->delete();
                    $companionDropped++;
                } else {
                    $row->forceFill(['guest_id' => $keep->id])->save();
                    $companionMoved++;
                }
            }

            $documentsMoved = GuestDocument::query()
                ->where('tenant_id', $keep->tenant_id)
                ->where('guest_id', $duplicate->id)
                ->update(['guest_id' => $keep->id]);

            $filled = [];
            foreach (self::CONTACT_FIELDS as $field) {
                if (blank($keep->{$field}) && filled($duplicate->{$field})) {
                    $keep->{$field} = $duplicate->{$field};
                    $filled[] = $field;
                }
            }

            if ($keep->getRawOriginal('id_number_encrypted') === null && $duplicate->getRawOriginal('id_number_encrypted') !== null) {
                $keep->doc_type = $duplicate->doc_type;
                $keep->issuing_country = $duplicate->issuing_country;
                $keep->id_number_encrypted = $duplicate->id_number_encrypted;
                $filled[] = 'id_number';
            } elseif ($keep->getRawOriginal('id_number_encrypted') === null && blank($keep->doc_type) && filled($duplicate->doc_type)) {
                $keep->doc_type = $duplicate->doc_type;
                $keep->issuing_country = $keep->issuing_country ?: $duplicate->issuing_country;
                $filled[] = 'doc_type';
            }

            if ($duplicate->is_vip && ! $keep->is_vip) {
                $keep->is_vip = true;
                $filled[] = 'is_vip';
            }
            if ($duplicate->is_blacklisted && ! $keep->is_blacklisted) {
                $keep->is_blacklisted = true;
                $keep->blacklist_reason = $duplicate->blacklist_reason;
                $filled[] = 'is_blacklisted';
            }

            $preferences = collect([$keep->preferences, $duplicate->preferences])
                ->map(fn ($p) => filled($p) ? trim((string) $p) : null)
                ->filter()
                ->unique()
                ->implode("\n");
            $preferences = $preferences === '' ? null : mb_substr($preferences, 0, self::PREFERENCES_MAX);
            if ($preferences !== $keep->preferences) {
                $keep->preferences = $preferences;
                $filled[] = 'preferences';
            }

            $keep->save();

            // Nothing points at the duplicate any more; a leftover reference fails the delete
            // (restrict) and rolls the whole merge back.
            $duplicate->delete();

            return [
                'reservations_moved' => $reservationsMoved,
                'companion_rows_moved' => $companionMoved,
                'companion_rows_dropped' => $companionDropped,
                'documents_moved' => $documentsMoved,
                'filled_fields' => $filled,
            ];
        });
    }
}

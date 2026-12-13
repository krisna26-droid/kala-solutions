<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\GuestDocument;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationGuest;
use App\Services\Guests\GuestMergeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * C5.1: one guest's profile. Guests belong to the tenant; the stays listed are those at the
 * active property. The identity number is never sent to the browser, only whether one is on file.
 */
class GuestProfileController extends Controller
{
    private const DOC_TYPES = ['PASSPORT', 'KTP', 'KITAS'];

    private const EDITABLE = ['first_name', 'last_name', 'email', 'phone', 'doc_type', 'issuing_country', 'nationality_code'];

    public function show(int $guest, Request $request): Response
    {
        $property = Property::activeOrFail();
        $model = $this->find($guest, $property);

        $companionOf = ReservationGuest::query()->where('guest_id', $model->id)->pluck('reservation_id');
        $stays = Reservation::query()
            ->where('property_id', $property->id)
            ->where(fn ($q) => $q->where('primary_guest_id', $model->id)->orWhereIn('id', $companionOf))
            ->orderByDesc('check_in_date')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (Reservation $r): array => [
                'id' => $r->id,
                'confirmation_code' => $r->confirmation_code,
                'status' => $r->status,
                'check_in_date' => $r->check_in_date->toDateString(),
                'check_out_date' => $r->check_out_date->toDateString(),
                'is_primary' => (int) $r->primary_guest_id === (int) $model->id,
                'estimated_total_minor' => (int) $r->estimated_total_minor,
                'currency_code' => $r->currency_code,
            ])
            ->values();

        $documents = GuestDocument::query()
            ->where('guest_id', $model->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn (GuestDocument $d): array => [
                'id' => $d->id,
                'document_type' => $d->document_type,
                'expires_at' => $d->expires_at?->toDateString(),
                'is_purged' => $d->isPurged(),
            ])
            ->values();

        $anonymized = self::isAnonymized($model);

        return Inertia::render('Guests/Show', [
            'guest' => [
                'id' => $model->id,
                'first_name' => $model->first_name,
                'last_name' => $model->last_name,
                'email' => $model->email,
                'phone' => $model->phone,
                'doc_type' => $model->doc_type,
                'issuing_country' => $model->issuing_country,
                'nationality_code' => $model->nationality_code,
                'has_id_number' => $model->getRawOriginal('id_number_encrypted') !== null,
                'is_anonymized' => $anonymized,
                'is_vip' => (bool) $model->is_vip,
                'is_blacklisted' => (bool) $model->is_blacklisted,
                'blacklist_reason' => $model->blacklist_reason,
                'preferences' => $model->preferences,
                'created_at' => $model->created_at?->toDateString(),
            ],
            'summary' => $this->summary($model, $property, $companionOf),
            'stays' => $stays,
            'documents' => $documents,
            'can_edit' => ! $anonymized,
            'can_blacklist' => ! $anonymized && self::canBlacklist($request),
            'can_merge' => $canMerge = (! $anonymized && self::canBlacklist($request)),
            'duplicates' => $canMerge ? $this->likelyDuplicates($model) : [],
        ]);
    }

    /**
     * C5.3b: folds the duplicate profile into this one and removes the duplicate. It cannot be
     * undone, so only an owner or manager may do it, and only between live profiles of this tenant.
     */
    public function merge(int $guest, Request $request, GuestMergeService $merger): RedirectResponse
    {
        abort_unless(self::canBlacklist($request), 403);

        $property = Property::activeOrFail();
        $keep = $this->find($guest, $property);
        $data = $request->validate(['duplicate_id' => ['required', 'integer']]);

        $duplicate = Guest::query()->where('tenant_id', $property->tenant_id)->find((int) $data['duplicate_id']);
        if ($duplicate === null || (int) $duplicate->id === (int) $keep->id) {
            throw ValidationException::withMessages(['duplicate_id' => 'Pilih profil tamu lain dari properti grup ini untuk digabung.']);
        }
        if (self::isAnonymized($keep) || self::isAnonymized($duplicate)) {
            throw ValidationException::withMessages(['duplicate_id' => 'Profil yang sudah dianonimkan (UU PDP) tidak bisa digabung.']);
        }

        $result = $merger->merge($keep, $duplicate);

        // Ids, counts and field names only: no personal data in the audit log.
        AuditLog::create([
            'tenant_id' => $keep->tenant_id,
            'actor_id' => $request->user()->id,
            'action' => 'guest.merged',
            'auditable_type' => Guest::class,
            'auditable_id' => $keep->id,
            'metadata' => ['merged_guest_id' => $duplicate->id, 'property_id' => $property->id] + $result,
        ]);

        return redirect("/guests/{$keep->id}")->with('success', 'Profil duplikat digabung ke profil ini.');
    }

    /**
     * Live profiles of the tenant that share this guest's email, phone or full name.
     *
     * @return list<array<string, mixed>>
     */
    private function likelyDuplicates(Guest $guest): array
    {
        $email = filled($guest->email) ? mb_strtolower(trim((string) $guest->email)) : null;
        $phone = filled($guest->phone) ? trim((string) $guest->phone) : null;

        return Guest::query()
            ->where('tenant_id', $guest->tenant_id)
            ->whereKeyNot($guest->id)
            ->notAnonymized()
            ->where(function ($q) use ($guest, $email, $phone): void {
                $q->where(fn ($n) => $n
                    ->whereRaw('LOWER(first_name) = ?', [mb_strtolower(trim((string) $guest->first_name))])
                    ->whereRaw('LOWER(last_name) = ?', [mb_strtolower(trim((string) $guest->last_name))]));
                if ($email !== null) {
                    $q->orWhereRaw('LOWER(email) = ?', [$email]);
                }
                if ($phone !== null) {
                    $q->orWhere('phone', $phone);
                }
            })
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(fn (Guest $g): array => [
                'id' => $g->id,
                'full_name' => trim($g->first_name . ' ' . $g->last_name),
                'email' => $g->email,
                'phone' => $g->phone,
                'is_vip' => (bool) $g->is_vip,
                'is_blacklisted' => (bool) $g->is_blacklisted,
                'has_id_number' => $g->getRawOriginal('id_number_encrypted') !== null,
                'stays' => Reservation::query()->where('primary_guest_id', $g->id)->count(),
                'created_at' => $g->created_at?->toDateString(),
            ])
            ->values()
            ->all();
    }

    /**
     * VIP and preferences are kept by anyone who looks after guests. Putting a guest on the blacklist,
     * lifting it or changing its reason is a decision for an owner or manager. The blacklist warns
     * staff at the desk and blocks nothing.
     */
    public function flags(int $guest, Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = $this->find($guest, $property);

        if (self::isAnonymized($model)) {
            return back()->withErrors(['guest' => 'Data tamu ini sudah dianonimkan (UU PDP) dan tidak bisa diubah lagi.']);
        }

        $data = $request->validate([
            'is_vip' => ['required', 'boolean'],
            'is_blacklisted' => ['required', 'boolean'],
            'preferences' => ['nullable', 'string', 'max:1000'],
            'blacklist_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $blacklisted = (bool) $data['is_blacklisted'];
        $reason = $blacklisted && filled($data['blacklist_reason'] ?? null) ? trim((string) $data['blacklist_reason']) : null;
        $blacklistChanges = $blacklisted !== (bool) $model->is_blacklisted || ($blacklisted && $reason !== $model->blacklist_reason);

        abort_if($blacklistChanges && ! self::canBlacklist($request), 403);

        if ($blacklisted && ($reason === null || mb_strlen($reason) < 3)) {
            throw ValidationException::withMessages(['blacklist_reason' => 'Alasan blacklist wajib diisi (minimal 3 karakter).']);
        }

        $values = [
            'is_vip' => (bool) $data['is_vip'],
            'preferences' => filled($data['preferences'] ?? null) ? trim((string) $data['preferences']) : null,
            'is_blacklisted' => $blacklisted,
            'blacklist_reason' => $reason,
        ];

        $changed = [];
        foreach ($values as $field => $value) {
            if ($model->{$field} !== $value) {
                $model->{$field} = $value;
                $changed[] = $field;
            }
        }

        if ($changed === []) {
            return back()->with('success', 'Tidak ada perubahan.');
        }

        $model->save();

        // Field names and the two flags only; preferences and the reason stay out of the audit log.
        AuditLog::create([
            'tenant_id' => $model->tenant_id,
            'actor_id' => $request->user()->id,
            'action' => 'guest.flags_updated',
            'auditable_type' => Guest::class,
            'auditable_id' => $model->id,
            'metadata' => [
                'fields' => $changed,
                'is_vip' => $values['is_vip'],
                'is_blacklisted' => $blacklisted,
                'property_id' => $property->id,
            ],
        ]);

        return back()->with('success', 'Catatan tamu diperbarui.');
    }

    /**
     * Stays and nights at this property as booker or accompanying guest; spend is what was charged
     * to the folios of the stays the guest booked (a companion's nights are on the booker's bill),
     * including fees of cancelled stays, per currency.
     *
     * @param  \Illuminate\Support\Collection<int, int>  $companionOf
     */
    private function summary(Guest $guest, Property $property, $companionOf): array
    {
        $reservations = Reservation::query()
            ->where('property_id', $property->id)
            ->where(fn ($q) => $q->where('primary_guest_id', $guest->id)->orWhereIn('id', $companionOf))
            ->get(['id', 'status', 'check_in_date', 'check_out_date', 'primary_guest_id']);

        $stayed = $reservations->whereIn('status', ['checked_in', 'checked_out']);
        $completed = $reservations->where('status', 'checked_out');

        $booked = $reservations->filter(fn (Reservation $r): bool => (int) $r->primary_guest_id === (int) $guest->id)->pluck('id');
        $entries = $booked->isEmpty() ? collect() : FolioEntry::query()
            ->whereIn('folio_id', Folio::query()->where('property_id', $property->id)->whereIn('reservation_id', $booked)->select('id'))
            ->get(['id', 'entry_type', 'amount_minor', 'reversed_entry_id', 'currency_code']);

        $spend = $entries->groupBy('currency_code')
            ->map(function ($group, $currency): array {
                $totals = FolioEntry::totals($group);

                return ['currency_code' => (string) $currency, 'charges_minor' => $totals['charges'], 'paid_minor' => $totals['payments']];
            })
            ->sortBy('currency_code')
            ->values();

        return [
            'completed_stays' => $completed->count(),
            'nights' => (int) $stayed->sum(fn (Reservation $r): int => (int) $r->check_in_date->diffInDays($r->check_out_date)),
            'last_departure' => $completed->max(fn (Reservation $r): string => $r->check_out_date->toDateString()),
            'spend' => $spend,
        ];
    }

    private static function canBlacklist(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && ((bool) $user->is_platform_admin || $user->hasAnyRole(['owner', 'manager']));
    }

    public function update(int $guest, Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = $this->find($guest, $property);

        if (self::isAnonymized($model)) {
            return back()->withErrors(['guest' => 'Data tamu ini sudah dianonimkan (UU PDP) dan tidak bisa diubah lagi.']);
        }

        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
            'doc_type' => ['nullable', 'in:' . implode(',', self::DOC_TYPES)],
            'issuing_country' => ['nullable', 'alpha', 'size:2'],
            'nationality_code' => ['nullable', 'alpha', 'size:2'],
            'id_number' => ['nullable', 'string', 'max:80'],
        ]);

        $newIdNumber = filled($data['id_number'] ?? null) ? trim((string) $data['id_number']) : null;
        $values = [];
        foreach (self::EDITABLE as $field) {
            $value = filled($data[$field] ?? null) ? trim((string) $data[$field]) : null;
            if ($value !== null && in_array($field, ['issuing_country', 'nationality_code'], true)) {
                $value = strtoupper($value);
            }
            $values[$field] = $value;
        }

        // The lookup hash of the identity number is built from the number, its type and its country,
        // so a number on file cannot lose either of them.
        if ($newIdNumber !== null || $model->getRawOriginal('id_number_encrypted') !== null) {
            $missing = [];
            foreach (['doc_type' => 'Jenis dokumen', 'issuing_country' => 'Negara penerbit'] as $field => $label) {
                if ($values[$field] === null) {
                    $missing[$field] = "{$label} wajib diisi selama nomor identitas tersimpan.";
                }
            }
            if ($missing !== []) {
                throw ValidationException::withMessages($missing);
            }
        }

        $changed = [];
        foreach ($values as $field => $value) {
            if ($model->{$field} !== $value) {
                $model->{$field} = $value;
                $changed[] = $field;
            }
        }
        if ($newIdNumber !== null && $newIdNumber !== (string) $model->id_number_encrypted) {
            $model->id_number_encrypted = $newIdNumber;
            $changed[] = 'id_number';
        }

        if ($changed === []) {
            return back()->with('success', 'Tidak ada perubahan.');
        }

        $model->save();

        // Field names only: the audit log must not become a second copy of personal data.
        AuditLog::create([
            'tenant_id' => $model->tenant_id,
            'actor_id' => $request->user()->id,
            'action' => 'guest.updated',
            'auditable_type' => Guest::class,
            'auditable_id' => $model->id,
            'metadata' => ['fields' => $changed, 'property_id' => $property->id],
        ]);

        return back()->with('success', 'Data tamu diperbarui.');
    }

    public static function isAnonymized(Guest $guest): bool
    {
        return $guest->anonymized_at !== null || $guest->first_name === 'ANONYMIZED';
    }

    private function find(int $guest, Property $property): Guest
    {
        $model = Guest::query()->findOrFail($guest);
        abort_unless((int) $model->tenant_id === (int) $property->tenant_id, 404);

        return $model;
    }
}

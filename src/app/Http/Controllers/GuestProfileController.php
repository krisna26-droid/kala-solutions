<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Guest;
use App\Models\GuestDocument;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationGuest;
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

    public function show(int $guest): Response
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
                'created_at' => $model->created_at?->toDateString(),
            ],
            'stays' => $stays,
            'documents' => $documents,
            'can_edit' => ! $anonymized,
        ]);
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

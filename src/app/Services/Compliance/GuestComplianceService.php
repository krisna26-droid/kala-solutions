<?php

namespace App\Services\Compliance;

use App\Models\ApoaReport;
use App\Models\Guest;
use App\Models\GuestDocument;
use App\Models\Property;
use App\Models\Tenant;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class GuestComplianceService
{
    /**
     * Encrypt and store a guest identity document (Passport/KTP/KITAS) under a tenant-isolated path.
     */
    public function storeEncryptedDocument(
        Tenant $tenant,
        Property $property,
        Guest $guest,
        string $documentType,
        string $rawBytes,
        string $mimeType = 'image/jpeg',
        int $retentionDays = 30,
        string $disk = 'local'
    ): GuestDocument {
        $uuid = (string) Str::uuid();
        $path = "tenants/{$tenant->uuid}/guest-documents/{$guest->id}/{$uuid}.enc";
        $encryptedPayload = Crypt::encryptString(base64_encode($rawBytes));

        Storage::disk($disk)->put($path, $encryptedPayload);

        return GuestDocument::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'guest_id' => $guest->id,
            'document_type' => $documentType,
            'storage_disk' => $disk,
            'storage_path' => $path,
            'mime_type' => $mimeType,
            'original_size_bytes' => strlen($rawBytes),
            'sha256_hash' => hash('sha256', $rawBytes),
            'expires_at' => now()->addDays($retentionDays),
        ]);
    }

    /**
     * Decrypt and return raw document bytes.
     */
    public function readDecryptedDocument(GuestDocument $document): string
    {
        if ($document->isPurged() || ! $document->storage_path) {
            throw new DomainException('Guest document has already been purged.');
        }

        if (! Storage::disk($document->storage_disk)->exists($document->storage_path)) {
            throw new DomainException('Encrypted document file not found in storage.');
        }

        $encrypted = Storage::disk($document->storage_disk)->get($document->storage_path);
        $decoded = base64_decode(Crypt::decryptString($encrypted), true);

        if ($decoded === false) {
            throw new DomainException('Failed to decode decrypted document.');
        }

        return $decoded;
    }

    /**
     * Purge all expired guest documents from storage without touching financial folios/invoices.
     */
    public function purgeExpiredDocuments(): int
    {
        $expired = GuestDocument::query()
            ->whereNull('purged_at')
            ->where('expires_at', '<=', now())
            ->get();

        $purgedCount = 0;

        foreach ($expired as $doc) {
            $this->purgeSingleDocument($doc);
            $purgedCount++;
        }

        return $purgedCount;
    }

    public function purgeSingleDocument(GuestDocument $doc): void
    {
        if ($doc->storage_path && Storage::disk($doc->storage_disk)->exists($doc->storage_path)) {
            Storage::disk($doc->storage_disk)->delete($doc->storage_path);
        }

        $doc->update([
            'storage_path' => null,
            'purged_at' => now(),
        ]);
    }

    /**
     * Generate an APOA / CAKRAWASI foreign guest compliance worksheet for Bali immigration/police reporting.
     * Supports multiple foreign guests per room.
     *
     * @param  Collection<int, array<string, mixed>>|array<int, array<string, mixed>>  $roomGuestEntries
     */
    public function generateForeignGuestReport(
        Property $property,
        string $reportDate,
        string $reportType,
        iterable $roomGuestEntries
    ): ApoaReport {
        $rows = [];

        foreach ($roomGuestEntries as $entry) {
            /** @var Guest $guest */
            $guest = $entry['guest'];
            $nationality = strtoupper((string) ($guest->nationality_code ?? ''));

            // Skip Indonesian citizens (WNI) for WNA APOA/CAKRAWASI reporting
            if ($nationality === '' || $nationality === 'ID') {
                continue;
            }

            $passportNumber = null;
            if (! empty($guest->passport_number_encrypted)) {
                try {
                    $passportNumber = Crypt::decryptString($guest->passport_number_encrypted);
                } catch (\Throwable) {
                    $passportNumber = '[UNREADABLE]';
                }
            }

            $guestName = $guest->full_name
                ?? trim(($guest->first_name ?? '') . ' ' . ($guest->last_name ?? ''))
                ?: 'Unknown Guest';

            $rows[] = [
                'room_number' => $entry['room_number'] ?? 'UNASSIGNED',
                'check_in' => $entry['check_in'] ?? $reportDate,
                'check_out' => $entry['check_out'] ?? null,
                'guest_id' => $guest->id,
                'full_name' => $guestName,
                'nationality_code' => $nationality,
                'passport_number' => $passportNumber,
                'visa_type' => $guest->visa_type,
                'arrival_port' => $guest->arrival_port,
                'arrival_date_indonesia' => $guest->arrival_date_indonesia,
            ];
        }

        return ApoaReport::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'report_date' => $reportDate,
            'report_type' => strtoupper($reportType),
            'foreign_guest_count' => count($rows),
            'payload_snapshot' => $rows,
        ]);
    }

    /**
     * Right to Erasure (UU PDP & GDPR): Anonymize guest PII and purge all identity documents
     * while preserving immutable financial folios/invoices and reservation history.
     */
    public function anonymizeGuestPii(Guest $guest): Guest
    {
        return DB::transaction(function () use ($guest) {
            // 1. Purge all stored identity documents for this guest
            $docs = GuestDocument::query()
                ->where('guest_id', $guest->id)
                ->whereNull('purged_at')
                ->get();

            foreach ($docs as $doc) {
                $this->purgeSingleDocument($doc);
            }

            // 2. Dynamically scrub PII columns present on the guests table
            $columns = Schema::getColumnListing('guests');
            $anonTag = 'ANONYMIZED-' . $guest->id;
            $updates = [];

            $piiMap = [
                'full_name' => $anonTag,
                'first_name' => 'ANONYMIZED',
                'last_name' => (string) $guest->id,
                'email' => null,
                'email_encrypted' => null,
                'email_blind_index' => null,
                'phone' => null,
                'phone_encrypted' => null,
                'phone_blind_index' => null,
                'id_number' => null,
                'id_number_encrypted' => null,
                'id_number_blind_index' => null,
                'passport_number_encrypted' => null,
                'passport_blind_index' => null,
                'visa_type' => null,
                'arrival_port' => null,
                'arrival_date_indonesia' => null,
                'address' => null,
                'notes' => null,
                // Free text staff keep about the guest can name them or their habits.
                'preferences' => null,
                'blacklist_reason' => null,
                'anonymized_at' => now(),
            ];

            foreach ($piiMap as $col => $value) {
                if (in_array($col, $columns, true)) {
                    $updates[$col] = $value;
                }
            }

            DB::table('guests')->where('id', $guest->id)->update($updates);

            return Guest::withoutGlobalScopes()->findOrFail($guest->id);
        });
    }
}

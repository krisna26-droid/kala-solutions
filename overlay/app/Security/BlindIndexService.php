<?php

declare(strict_types=1);

namespace App\Security;

final class BlindIndexService
{
    public function __construct(private readonly string $masterKey)
    {
        if (strlen($this->masterKey) < 32) {
            throw new \InvalidArgumentException('BLIND_INDEX_MASTER_KEY must be at least 32 characters.');
        }
    }

    public function normalizeDocumentNumber(string $rawNumber): string
    {
        $cleaned = preg_replace('/[^A-Za-z0-9]/', '', $rawNumber) ?? '';

        return strtoupper($cleaned);
    }

    /**
     * Derive a per-tenant HMAC key via HKDF-SHA256 so blind indexes cannot be correlated across hotels.
     */
    public function hashGuestDocument(
        string $tenantUuid,
        string $docType,
        string $issuingCountryIso2,
        string $rawDocumentNumber
    ): string {
        $tenantKey = hash_hkdf('sha256', $this->masterKey, 32, 'kala-blind-index:' . strtolower($tenantUuid));
        $normalized = $this->normalizeDocumentNumber($rawDocumentNumber);
        $payload = implode('|', [
            strtoupper(trim($docType)),
            strtoupper(trim($issuingCountryIso2)),
            $normalized,
        ]);

        return hash_hmac('sha256', $payload, $tenantKey);
    }
}

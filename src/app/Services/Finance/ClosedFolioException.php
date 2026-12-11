<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\Folio;
use RuntimeException;

/** A folio closed at check-out is final: only reversals (and late online payments) may still reach it. */
final class ClosedFolioException extends RuntimeException
{
    public function __construct(public readonly string $folioNumber)
    {
        parent::__construct("Folio {$folioNumber} sudah ditutup saat check-out. Koreksi hanya bisa lewat reversal.");
    }

    public static function unlessOpen(Folio $folio): void
    {
        if ($folio->status === 'closed') {
            throw new self((string) $folio->folio_number);
        }
    }
}

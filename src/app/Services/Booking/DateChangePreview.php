<?php

declare(strict_types=1);

namespace App\Services\Booking;

/**
 * @internal Carries a guest's date-change quote out of the transaction that worked it out, so the
 * transaction rolls back and nothing is kept. Only GuestDateChangeService throws and catches it.
 */
final class DateChangePreview extends \RuntimeException
{
    /** @param array<string, mixed> $quote */
    public function __construct(public readonly array $quote)
    {
        parent::__construct('Date change preview.');
    }
}

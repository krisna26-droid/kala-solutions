<?php

declare(strict_types=1);

namespace App\Services\Finance;

use RuntimeException;

/** A refund can only hand back what the guest is owed: the folio's credit. */
final class RefundExceedsCreditException extends RuntimeException
{
    public function __construct(public readonly int $creditMinor)
    {
        parent::__construct($creditMinor > 0
            ? __('errors.refund_over_credit', ['credit' => $creditMinor])
            : __('errors.no_credit'));
    }
}

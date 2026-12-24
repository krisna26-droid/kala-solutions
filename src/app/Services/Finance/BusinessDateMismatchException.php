<?php

declare(strict_types=1);

namespace App\Services\Finance;

use RuntimeException;

/** The property moved on to another business date since the user confirmed the night audit. */
final class BusinessDateMismatchException extends RuntimeException
{
    public function __construct(public readonly string $expected, public readonly string $actual)
    {
        parent::__construct(__('errors.business_date_moved', ['actual' => $actual, 'expected' => $expected]));
    }
}

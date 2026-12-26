<?php

declare(strict_types=1);

namespace App\Services\Finance;

use RuntimeException;

/**
 * The night audit was asked to close a day on which guests due to leave are still checked in.
 * Closing it would leave their rooms looking free for tonight while they are still in them.
 */
final class DeparturesPendingException extends RuntimeException
{
    /** @param list<string> $confirmationCodes */
    public function __construct(public readonly array $confirmationCodes)
    {
        $shown = array_slice($confirmationCodes, 0, 10);
        $more = count($confirmationCodes) - count($shown);

        parent::__construct(__('errors.audit_departures_pending', [
            'codes' => implode(', ', $shown) . ($more > 0 ? ' (+' . $more . ')' : ''),
        ]));
    }
}

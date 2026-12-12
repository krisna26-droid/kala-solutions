<?php

declare(strict_types=1);

namespace App\Services\Channels;

use DomainException;

/** A channel event (cancellation or change) that cannot be applied: unknown booking (404) or a stay it may not change (409). */
final class OtaEventRejectedException extends DomainException
{
    public function __construct(string $message, public readonly int $httpStatus)
    {
        parent::__construct($message);
    }
}

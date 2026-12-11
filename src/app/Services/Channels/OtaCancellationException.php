<?php

declare(strict_types=1);

namespace App\Services\Channels;

use DomainException;

/** A channel cancellation that cannot be applied: unknown booking (404) or a stay past arrival (409). */
final class OtaCancellationException extends DomainException
{
    public function __construct(string $message, public readonly int $httpStatus)
    {
        parent::__construct($message);
    }
}

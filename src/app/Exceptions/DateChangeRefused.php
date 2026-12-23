<?php

declare(strict_types=1);

namespace App\Exceptions;

/** A guest's date change that cannot be made online; `reason` is a short code, the message is for the guest. */
final class DateChangeRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Finance;

/** The discount is zero or more than what is left of the line (C4.2). */
class DiscountTooLargeException extends \RuntimeException
{
}

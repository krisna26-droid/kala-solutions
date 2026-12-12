<?php

declare(strict_types=1);

namespace App\Services\Finance;

/** The line is not a charge that can be discounted (C4.2). */
class DiscountNotAllowedException extends \RuntimeException
{
}

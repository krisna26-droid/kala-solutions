<?php

declare(strict_types=1);

namespace App\Services\Booking;

use RuntimeException;

/** C8.2b: the promo code was used up by another booking between the quote and the checkout. */
final class PromoCodeUsedUp extends RuntimeException
{
}

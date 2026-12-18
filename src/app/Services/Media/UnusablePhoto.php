<?php

declare(strict_types=1);

namespace App\Services\Media;

/** An upload that cannot become a room photo; the message is shown to staff. */
final class UnusablePhoto extends \RuntimeException
{
}

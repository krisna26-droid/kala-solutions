<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Property;
use Carbon\CarbonInterface;

/**
 * Times are stored in UTC; staff and guests read them in the property's own time zone.
 * Used where a time is sent to the page as text (ISO strings are converted by the browser instead).
 */
final class LocalTime
{
    public static function format(?CarbonInterface $time, Property $property, string $format = 'Y-m-d H:i'): ?string
    {
        if ($time === null) {
            return null;
        }

        return $time->copy()->setTimezone(self::zone($property))->format($format);
    }

    public static function zone(Property $property): string
    {
        $zone = (string) ($property->timezone ?: 'UTC');

        return in_array($zone, timezone_identifiers_list(), true) ? $zone : 'UTC';
    }
}

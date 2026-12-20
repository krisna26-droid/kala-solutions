<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Reservation;
use Tests\TestCase;

/**
 * Every source a reservation can carry has a readable name in both languages, so reports and the
 * reservation page never show a raw code such as "booking_com" to staff.
 */
class BookingSourceLabelsTest extends TestCase
{
    /** Sources written by the booking engine and the channel manager, next to the ones staff pick. */
    private const SYSTEM_SOURCES = ['booking_engine', 'booking_com', 'agoda', 'expedia', 'airbnb', 'channex'];

    public function test_every_reservation_source_has_a_label_in_english_and_indonesian(): void
    {
        foreach (['en', 'id'] as $locale) {
            $dictionary = json_decode(
                (string) file_get_contents(resource_path("js/i18n/{$locale}.json")),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );
            $labels = $dictionary['reservation_detail']['sources'] ?? [];

            foreach ([...Reservation::SOURCE_OPTIONS, ...self::SYSTEM_SOURCES] as $source) {
                $this->assertArrayHasKey($source, $labels, "{$locale}.json has no label for the {$source} source");
                $this->assertNotSame('', trim((string) $labels[$source]));
                $this->assertStringNotContainsString('_', (string) $labels[$source], "{$locale}.json shows {$source} as a code");
            }
        }
    }
}

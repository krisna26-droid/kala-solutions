<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Exceptions\BookingConflictException;
use App\Exceptions\BookingHorizonException;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\RoomType;
use App\Models\TaxRule;
use App\Services\Booking\AllotmentHolds;
use App\Services\Booking\ReservationBookingService;
use App\Services\Finance\FolioService;
use App\Services\Finance\TaxCalculatorService;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Upcoming reservations from a Cloudbeds reservations export (CSV), checked row by row before
 * anything is written. Only confirmed bookings arriving on or after the business date are
 * imported, each with its guest, rooms and price; what the guest already paid in Cloudbeds is
 * put on the folio as a payment made before go-live. A row's Cloudbeds reservation number is
 * kept, so importing the same file again never books it twice.
 */
final class CloudbedsReservationImport
{
    public const MAX_ROWS = 5000;

    public const DATE_FORMATS = ['d/m/Y', 'm/d/Y', 'Y-m-d'];

    /** accommodation: room price before taxes; grand_total: what the guest pays, taxes included; current: this property's daily rates. */
    public const PRICE_MODES = ['accommodation', 'grand_total', 'current'];

    /** The columns read, with the header names Cloudbeds and similar exports use (compared without case, spaces or punctuation). */
    public const FIELDS = [
        'reservation_number' => ['reservationnumber', 'reservation', 'confirmationnumber', 'bookingnumber', 'reservationid'],
        'name' => ['name', 'guestname', 'fullname'],
        'first_name' => ['firstname'],
        'last_name' => ['lastname', 'surname'],
        'email' => ['email', 'guestemail'],
        'phone' => ['phonenumber', 'phone', 'mobile'],
        'check_in' => ['checkindate', 'checkin', 'arrivaldate', 'arrival'],
        'check_out' => ['checkoutdate', 'checkout', 'departuredate', 'departure'],
        'adults' => ['adults'],
        'children' => ['children', 'kids'],
        'status' => ['status', 'reservationstatus'],
        'room_type' => ['roomtype', 'roomtypes', 'accommodationtype'],
        'room_number' => ['roomnumbername', 'roomnumber', 'roomnumbers', 'roomname'],
        'accommodation_total' => ['accommodationtotal', 'roomtotal', 'roomrevenue'],
        'grand_total' => ['grandtotal', 'totalprice', 'total'],
        'amount_paid' => ['amountpaid', 'paid'],
        'source' => ['source'],
        'special_requests' => ['specialrequests'],
        'notes' => ['notes'],
    ];

    private const REQUIRED = ['reservation_number', 'check_in', 'check_out', 'room_type'];

    public function __construct(
        private readonly ReservationBookingService $booking,
        private readonly FolioService $folios,
        private readonly TaxCalculatorService $taxes,
        private readonly AllotmentHolds $holds,
    ) {}

    /**
     * @return array{headers: list<string>, rows: list<array<string, string>>}
     */
    public function read(string $path): array
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            throw ValidationException::withMessages(['file' => __('errors.import_unreadable')]);
        }

        try {
            $first = (string) fgets($handle);
            $first = preg_replace('/^\xEF\xBB\xBF/', '', $first) ?? $first;
            $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
            $headers = array_map(fn ($h): string => trim((string) $h), str_getcsv(rtrim($first, "\r\n"), $delimiter));

            $rows = [];
            while (($values = fgetcsv($handle, 0, $delimiter)) !== false) {
                if ($values === [null] || implode('', array_map('strval', $values)) === '') {
                    continue;
                }
                if (count($rows) >= self::MAX_ROWS) {
                    throw ValidationException::withMessages(['file' => __('errors.import_too_many_rows', ['max' => self::MAX_ROWS])]);
                }
                $row = [];
                foreach ($headers as $i => $header) {
                    $row[$header] = trim((string) ($values[$i] ?? ''));
                }
                $rows[] = $row;
            }
        } finally {
            fclose($handle);
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    /**
     * Which header each field is read from: the one given, else the first header that matches.
     *
     * @param list<string> $headers
     * @param array<string, string|null> $given
     * @return array<string, string|null>
     */
    public function mapping(array $headers, array $given = []): array
    {
        $byKey = [];
        foreach ($headers as $header) {
            $byKey[self::key($header)] ??= $header;
        }

        $mapping = [];
        foreach (self::FIELDS as $field => $names) {
            if (array_key_exists($field, $given)) {
                $mapping[$field] = in_array($given[$field], $headers, true) ? $given[$field] : null;
                continue;
            }
            $mapping[$field] = null;
            foreach ($names as $name) {
                if (isset($byKey[$name])) {
                    $mapping[$field] = $byKey[$name];
                    break;
                }
            }
        }

        $missing = array_filter(self::REQUIRED, fn (string $field): bool => $mapping[$field] === null);
        if ($missing !== [] || ($mapping['name'] === null && $mapping['first_name'] === null)) {
            throw ValidationException::withMessages(['file' => __('errors.import_missing_columns')]);
        }

        return $mapping;
    }

    /**
     * The room type names found in the file, each with the room type it goes to here (by name or
     * code, or as picked by staff; null when none).
     *
     * @param list<array<string, string>> $rows
     * @param array<string, string> $mapping
     * @param array<string, mixed> $given
     * @return array<string, int|null>
     */
    public function roomTypes(Property $property, array $rows, array $mapping, array $given = []): array
    {
        $types = RoomType::query()->where('property_id', $property->id)->where('is_active', true)->get(['id', 'code', 'name']);
        $found = [];
        foreach ($rows as $row) {
            foreach (self::split($row[$mapping['room_type']] ?? '') as $name) {
                $found[$name] = true;
            }
        }

        $result = [];
        foreach (array_keys($found) as $name) {
            if (array_key_exists($name, $given)) {
                $id = (int) $given[$name];
                $result[$name] = $types->firstWhere('id', $id)?->id;
                continue;
            }
            $match = $types->first(fn (RoomType $type): bool => mb_strtolower($type->name) === mb_strtolower($name) || mb_strtolower($type->code) === mb_strtolower($name));
            $result[$name] = $match?->id;
        }

        return $result;
    }

    /**
     * What happens to each row: import, skip (with why) or error (with what to fix).
     *
     * @param list<array<string, string>> $rows
     * @param array<string, string|null> $mapping
     * @param array<string, int|null> $roomTypes
     * @return list<array<string, mixed>>
     */
    public function plan(Property $property, array $rows, array $mapping, array $roomTypes, string $dateFormat, string $priceMode): array
    {
        $businessDate = CarbonImmutable::parse($property->current_business_date)->toDateString();
        $references = array_filter(array_map(fn (array $row): string => $row[$mapping['reservation_number']] ?? '', $rows));
        $imported = Reservation::withoutGlobalScopes()->where('property_id', $property->id)
            ->whereIn('import_reference', $references)->pluck('import_reference')->flip();
        $typeNames = RoomType::query()->where('property_id', $property->id)->pluck('name', 'id');
        $seen = [];

        $plans = [];
        foreach ($rows as $index => $row) {
            $get = fn (string $field): string => $mapping[$field] === null ? '' : (string) ($row[$mapping[$field]] ?? '');
            $reference = $get('reservation_number');
            [$first, $last] = $this->names($get('name'), $get('first_name'), $get('last_name'));
            $plan = [
                'line' => $index + 2,
                'reference' => $reference,
                'guest' => trim($first . ' ' . $last),
                'check_in' => null,
                'check_out' => null,
                'rooms' => null,
                'room_total_minor' => null,
                'paid_minor' => self::money($get('amount_paid')) ?? 0,
                'source' => self::source($get('source')),
                'action' => 'import',
                'reason' => null,
                'warnings' => [],
            ];
            $reject = function (string $action, string $reason) use (&$plan): void {
                $plan['action'] = $action;
                $plan['reason'] = $reason;
            };

            $status = self::key($get('status'));
            $checkIn = self::date($get('check_in'), $dateFormat);
            $checkOut = self::date($get('check_out'), $dateFormat);
            $plan['check_in'] = $checkIn;
            $plan['check_out'] = $checkOut;

            if ($reference === '') {
                $reject('error', __('errors.import_no_reference'));
            } elseif (isset($seen[$reference])) {
                $reject('skip', __('errors.import_duplicate_row', ['line' => $seen[$reference]]));
            } elseif ($imported->has($reference)) {
                $reject('skip', __('errors.import_already_imported'));
            } elseif (in_array($status, ['canceled', 'cancelled'], true)) {
                $reject('skip', __('errors.import_cancelled'));
            } elseif (in_array($status, ['checkedout', 'noshow'], true)) {
                $reject('skip', __('errors.import_closed', ['status' => $get('status')]));
            } elseif ($checkIn === null || $checkOut === null || $checkOut <= $checkIn) {
                $reject('error', __('errors.import_bad_dates', ['format' => $dateFormat]));
            } elseif ($checkIn < $businessDate) {
                $reject('skip', __('errors.import_arrived_before', ['date' => $businessDate]));
            } elseif ($status !== '' && ! in_array($status, ['confirmed', 'notconfirmed', 'tentative', 'pending'], true)) {
                $reject('skip', __('errors.import_status_not_imported', ['status' => $get('status')]));
            } elseif ($plan['guest'] === '') {
                $reject('error', __('errors.import_no_guest'));
            }
            $seen[$reference] ??= $plan['line'];

            if ($plan['action'] === 'import') {
                $names = self::split($get('room_type'));
                $numbers = array_values(array_filter(self::split($get('room_number')), fn (string $n): bool => ! in_array(mb_strtolower($n), ['n/a', '-', 'unassigned'], true)));
                if ($names === []) {
                    $reject('error', __('errors.import_no_room_type'));
                } else {
                    $rooms = [];
                    foreach ($names as $i => $name) {
                        $typeId = $roomTypes[$name] ?? null;
                        if ($typeId === null) {
                            $reject('error', __('errors.import_unknown_room_type', ['type' => $name]));
                            break;
                        }
                        $rooms[] = ['room_type_id' => $typeId, 'number' => count($numbers) === count($names) ? $numbers[$i] : null];
                    }
                    if ($plan['action'] === 'import') {
                        if ($numbers !== [] && count($numbers) !== count($names)) {
                            $plan['warnings'][] = __('errors.import_room_numbers_ignored');
                        }
                        $plan['_rooms'] = $rooms;
                        $plan['rooms'] = implode(', ', array_map(fn (array $r): string => trim($typeNames[$r['room_type_id']] . ' ' . ($r['number'] ?? '')), $rooms));
                    }
                }
            }

            if ($plan['action'] === 'import' && $priceMode !== 'current') {
                $total = $priceMode === 'accommodation' ? self::money($get('accommodation_total')) : self::money($get('grand_total'));
                if ($total === null) {
                    $reject('error', __($priceMode === 'accommodation' ? 'errors.import_no_accommodation_total' : 'errors.import_no_grand_total'));
                } else {
                    $plan['room_total_minor'] = $priceMode === 'grand_total' ? $this->roomPriceOf($property, $total, $plan['source']) : $total;
                }
            }

            if ($plan['action'] === 'import') {
                $plan['_guest'] = ['first_name' => $first, 'last_name' => $last, 'email' => $get('email'), 'phone' => $get('phone')];
                $plan['_occupancy'] = [max(1, (int) $get('adults') ?: 1), max(0, (int) $get('children'))];
                $plan['_note'] = implode(' · ', array_filter([
                    'Cloudbeds ' . $reference,
                    $get('source'),
                    $get('special_requests'),
                    $get('notes'),
                ]));
            }

            $plans[] = $plan;
        }

        return $plans;
    }

    /**
     * Writes the rows planned for import, each on its own: one that fails is reported and the rest go on.
     *
     * @param list<array<string, mixed>> $plans
     * @return array{imported: int, skipped: int, failed: int, problems: list<array{line: int, reference: string, reason: string}>}
     */
    public function run(Property $property, array $plans, ?int $userId): array
    {
        $result = ['imported' => 0, 'skipped' => 0, 'failed' => 0, 'problems' => []];
        $businessDate = CarbonImmutable::parse($property->current_business_date)->toDateString();

        foreach ($plans as $plan) {
            if ($plan['action'] !== 'import') {
                $result[$plan['action'] === 'skip' ? 'skipped' : 'failed']++;
                if ($plan['action'] === 'error') {
                    $result['problems'][] = ['line' => $plan['line'], 'reference' => $plan['reference'], 'reason' => (string) $plan['reason']];
                }
                continue;
            }

            try {
                DB::transaction(fn () => $this->importOne($property, $plan, $businessDate, $userId));
                $result['imported']++;
            } catch (BookingConflictException|BookingHorizonException $e) {
                $result['failed']++;
                $result['problems'][] = ['line' => $plan['line'], 'reference' => $plan['reference'], 'reason' => $e->getMessage()];
            } catch (UniqueConstraintViolationException) {
                // The same file imported at the same moment from another tab: that one booked it.
                $result['skipped']++;
            }
        }

        return $result;
    }

    /** @param array<string, mixed> $plan */
    private function importOne(Property $property, array $plan, string $businessDate, ?int $userId): void
    {
        $checkIn = CarbonImmutable::parse($plan['check_in']);
        $checkOut = CarbonImmutable::parse($plan['check_out']);
        $nights = [];
        for ($night = $checkIn; $night < $checkOut; $night = $night->addDay()) {
            $nights[] = $night->toDateString();
        }

        // Spread the room price over every room and night; any rounding left goes on the first night.
        $units = count($plan['_rooms']) * count($nights);
        $perNight = $plan['room_total_minor'] === null ? null : intdiv((int) $plan['room_total_minor'], $units);
        $remainder = $plan['room_total_minor'] === null ? 0 : (int) $plan['room_total_minor'] - $perNight * $units;

        $requests = [];
        $notAssigned = [];
        foreach ($plan['_rooms'] as $i => $room) {
            $request = ['room_type_id' => $room['room_type_id']];
            if ($room['number'] !== null) {
                $roomId = $this->freeRoom($property, $room['room_type_id'], $room['number'], $nights);
                if ($roomId === null) {
                    $notAssigned[] = $room['number'];
                } else {
                    $request['room_id'] = $roomId;
                }
            }
            if ($perNight !== null) {
                $request['nightly_rates'] = [];
                foreach ($nights as $n => $night) {
                    $request['nightly_rates'][$night] = $perNight + ($i === 0 && $n === 0 ? $remainder : 0);
                }
            }
            $requests[] = $request;
        }

        $note = $plan['_note'] . ($notAssigned === [] ? '' : ' · Rooms in Cloudbeds (not free here): ' . implode(', ', $notAssigned));

        // The booking was already sold: allotment holds do not turn it away.
        $reservation = $this->holds->ignoring(fn () => $this->booking->createReservation(
            $property, $this->guest($property, $plan['_guest']), $checkIn, $checkOut, $requests,
            $plan['source'], $note, applyPropertyPolicy: false,
        ));
        $reservation->forceFill([
            'import_reference' => $plan['reference'],
            'adults' => $plan['_occupancy'][0],
            'children' => $plan['_occupancy'][1],
        ])->save();

        if ((int) $plan['paid_minor'] > 0) {
            $this->folios->recordPriorPayment(
                $this->folios->getOrCreatePrimaryFolio($reservation),
                (int) $plan['paid_minor'],
                $businessDate,
                $userId,
                'Paid earlier in Cloudbeds (' . $plan['reference'] . ')',
            );
        }
    }

    /** @param list<string> $nights */
    private function freeRoom(Property $property, int $roomTypeId, string $number, array $nights): ?int
    {
        $room = Room::query()->where('property_id', $property->id)->where('room_type_id', $roomTypeId)
            ->where('is_active', true)->where('room_number', $number)->first();
        if ($room === null) {
            return null;
        }
        $taken = RoomNight::query()->where('room_id', $room->id)->whereIn('stay_date', $nights)->exists();

        return $taken ? null : (int) $room->id;
    }

    /** @param array{first_name: string, last_name: string, email: string, phone: string} $data */
    private function guest(Property $property, array $data): Guest
    {
        $email = mb_strtolower(trim($data['email']));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $existing = Guest::query()->where('tenant_id', $property->tenant_id)->notAnonymized()
                ->whereRaw('LOWER(email) = ?', [$email])->orderBy('id')->first();
            if ($existing !== null) {
                return $existing;
            }
        } else {
            $email = '';
        }

        return Guest::create([
            'tenant_id' => $property->tenant_id,
            'first_name' => mb_substr($data['first_name'], 0, 100),
            'last_name' => mb_substr($data['last_name'], 0, 100),
            'email' => $email === '' ? null : $email,
            'phone' => $data['phone'] === '' ? null : mb_substr($data['phone'], 0, 50),
        ]);
    }

    /** The room price before taxes in a total the guest pays with taxes (nett prices are kept as they are). */
    private function roomPriceOf(Property $property, int $grandTotal, string $source): int
    {
        $rules = TaxRule::forCharge((int) $property->id, TaxRule::CATEGORY_ROOM, $source);
        if ($rules->isEmpty() || (bool) $rules->first()->is_inclusive) {
            return $grandTotal;
        }
        $sample = 1_000_000;
        $gross = (int) $this->taxes->calculate($sample, $rules)['total_minor'];

        return $gross <= 0 ? $grandTotal : (int) round($grandTotal * $sample / $gross);
    }

    /** @return array{0: string, 1: string} */
    private function names(string $full, string $first, string $last): array
    {
        if (trim($first) !== '' || trim($last) !== '') {
            return [trim($first), trim($last)];
        }
        $parts = preg_split('/\s+/u', trim($full), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($parts) <= 1) {
            return [$parts[0] ?? '', ''];
        }
        $lastName = array_pop($parts);

        return [implode(' ', $parts), $lastName];
    }

    /** Booking sources as this system names them; anything else counts as direct (the original stays in the note). */
    public static function source(string $value): string
    {
        $text = mb_strtolower($value);

        return match (true) {
            str_contains($text, 'booking.com') => 'booking_com',
            str_contains($text, 'expedia') => 'expedia',
            str_contains($text, 'agoda') => 'agoda',
            str_contains($text, 'airbnb') => 'airbnb',
            str_contains($text, 'website'), str_contains($text, 'booking engine') => 'booking_engine',
            str_contains($text, 'walk') => 'walk_in',
            str_contains($text, 'phone') => 'phone',
            str_contains($text, 'email') => 'email',
            str_contains($text, 'agent') => 'agent',
            str_contains($text, 'corporate') => 'corporate',
            default => 'direct',
        };
    }

    /** "Rp1.122.660,00", "1,122,660.00" or "1122660" as whole currency units; null when empty or unreadable. */
    public static function money(string $value): ?int
    {
        $clean = preg_replace('/[^0-9.,\-]/', '', $value) ?? '';
        if ($clean === '' || ! preg_match('/\d/', $clean)) {
            return null;
        }
        $lastDot = strrpos($clean, '.');
        $lastComma = strrpos($clean, ',');
        if ($lastDot !== false && $lastComma !== false) {
            $decimal = $lastDot > $lastComma ? '.' : ',';
        } elseif ($lastDot !== false || $lastComma !== false) {
            $sep = $lastDot !== false ? '.' : ',';
            $decimal = substr_count($clean, $sep) === 1 && strlen($clean) - (int) strrpos($clean, $sep) - 1 === 2 ? $sep : null;
        } else {
            $decimal = null;
        }
        $thousands = $decimal === '.' ? ',' : '.';
        $normal = str_replace($decimal === null ? ['.', ','] : [$thousands], '', $clean);
        if ($decimal === ',') {
            $normal = str_replace(',', '.', $normal);
        }

        return is_numeric($normal) ? (int) round((float) $normal) : null;
    }

    public static function date(string $value, string $format): ?string
    {
        $value = trim(explode(' ', trim($value))[0] ?? '');
        if ($value === '') {
            return null;
        }
        foreach (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? ['Y-m-d'] : [$format] as $candidate) {
            $date = \DateTimeImmutable::createFromFormat('!' . $candidate, $value);
            if ($date !== false && $date->format($candidate) === $value) {
                return $date->format('Y-m-d');
            }
        }
        // Days and months without a leading zero (1/2/2027).
        $date = \DateTimeImmutable::createFromFormat('!' . str_replace(['d', 'm'], ['j', 'n'], $format), $value);

        return $date === false ? null : $date->format('Y-m-d');
    }

    /** @return list<string> */
    private static function split(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value)), fn (string $part): bool => $part !== ''));
    }

    private static function key(string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower($value)) ?? '';
    }
}

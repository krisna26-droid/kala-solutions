<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\LocalTime;
use App\Models\ApoaReport;
use App\Models\Guest;
use App\Models\GuestDocument;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationGuest;
use App\Models\Tenant;
use App\Services\Compliance\GuestComplianceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class GuestComplianceController extends Controller
{
    private const PAGE_SIZE = 25;

    private const NO_STAYS = ['completed' => 0, 'last_departure' => null, 'in_house' => false, 'next_arrival' => null];

    public function __construct(
        private readonly GuestComplianceService $complianceService
    ) {}

    public function index(Request $request): Response
    {
        $property = Property::activeOrFail();
        $search = mb_substr(trim((string) $request->query('search', '')), 0, 100);

        $guestsQuery = Guest::query()
            ->where('tenant_id', $property->tenant_id)
            ->orderByDesc('id');

        $guestsQuery->matching($search);

        $page = $guestsQuery->paginate(self::PAGE_SIZE)->withQueryString();
        $guests = collect($page->items());

        $documentsByGuest = GuestDocument::query()
            ->where('tenant_id', $property->tenant_id)
            ->whereIn('guest_id', $guests->pluck('id'))
            ->orderByDesc('id')
            ->get()
            ->groupBy('guest_id');

        $stays = $this->staysAt($property, $guests->pluck('id'));

        $guestRows = $guests->map(function (Guest $guest) use ($documentsByGuest, $property, $stays): array {
            $docs = ($documentsByGuest->get($guest->id) ?? collect())->map(fn (GuestDocument $d) => [
                'id' => $d->id,
                'document_type' => $d->document_type,
                'mime_type' => $d->mime_type,
                'original_size_bytes' => $d->original_size_bytes,
                'expires_at' => $d->expires_at?->toDateString(),
                'purged_at' => LocalTime::format($d->purged_at, $property),
                'is_purged' => $d->isPurged(),
            ])->values();

            $isAnonymized = GuestProfileController::isAnonymized($guest);

            return [
                'id' => $guest->id,
                'uuid' => $guest->uuid,
                'first_name' => $guest->first_name,
                'last_name' => $guest->last_name,
                'email' => $guest->email,
                'phone' => $guest->phone,
                'doc_type' => $guest->doc_type,
                'issuing_country' => $guest->issuing_country,
                'is_anonymized' => $isAnonymized,
                'is_vip' => (bool) $guest->is_vip,
                'is_blacklisted' => (bool) $guest->is_blacklisted,
                'stays' => $stays[$guest->id] ?? self::NO_STAYS,
                'documents' => $docs,
            ];
        })->values();

        $apoaReports = ApoaReport::query()
            ->where('property_id', $property->id)
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn (ApoaReport $r) => [
                'id' => $r->id,
                'report_date' => $r->report_date?->toDateString(),
                'report_type' => $r->report_type,
                'foreign_guest_count' => $r->foreign_guest_count,
                'submitted_at' => LocalTime::format($r->submitted_at, $property),
                'payload_snapshot' => $r->payload_snapshot ?? [],
            ])->values();

        return Inertia::render('Guests/Index', [
            // Plain YYYY-MM-DD: the APOA form puts it in a date field.
            'businessDate' => \Carbon\CarbonImmutable::parse($property->current_business_date)->toDateString(),
            'filters' => ['search' => $search],
            'guests' => $guestRows,
            'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'apoaReports' => $apoaReports,
        ]);
    }

    /**
     * Stays at this property of the guests on the page, as booker or accompanying guest, counted
     * like the guest profile: completed stays and the last departure, whether one is in house, and
     * the next confirmed arrival (also one due earlier and not here yet). Cancelled and no-show
     * stays do not count. Two queries for the whole page.
     *
     * @param  Collection<int, int>  $guestIds
     * @return array<int, array{completed: int, last_departure: ?string, in_house: bool, next_arrival: ?string}>
     */
    private function staysAt(Property $property, Collection $guestIds): array
    {
        if ($guestIds->isEmpty()) {
            return [];
        }

        $companions = ReservationGuest::query()->whereIn('guest_id', $guestIds)->get(['reservation_id', 'guest_id']);
        $companionsOf = $companions->groupBy('reservation_id');
        $businessDate = \Carbon\CarbonImmutable::parse($property->current_business_date)->toDateString();

        $reservations = Reservation::query()
            ->where('property_id', $property->id)
            ->whereIn('status', ['confirmed', 'checked_in', 'checked_out'])
            ->where(fn ($q) => $q->whereIn('primary_guest_id', $guestIds)->orWhereIn('id', $companions->pluck('reservation_id')))
            ->get(['id', 'primary_guest_id', 'status', 'check_in_date', 'check_out_date']);

        $stays = [];
        foreach ($reservations as $r) {
            $people = collect([(int) $r->primary_guest_id])
                ->merge(($companionsOf->get($r->id) ?? collect())->pluck('guest_id')->map(fn ($id): int => (int) $id))
                ->unique()
                ->filter(fn (int $id): bool => $guestIds->contains($id));

            foreach ($people as $guestId) {
                $entry = $stays[$guestId] ?? self::NO_STAYS;
                $in = $r->check_in_date->toDateString();
                $out = $r->check_out_date->toDateString();
                if ($r->status === 'checked_out') {
                    $entry['completed']++;
                    $entry['last_departure'] = max($entry['last_departure'] ?? $out, $out);
                } elseif ($r->status === 'checked_in') {
                    $entry['in_house'] = true;
                } elseif ($out > $businessDate) {
                    $entry['next_arrival'] = min($entry['next_arrival'] ?? $in, $in);
                }
                $stays[$guestId] = $entry;
            }
        }

        return $stays;
    }

    public function store(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();

        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:40'],
            'doc_type' => ['nullable', 'in:PASSPORT,KTP,KITAS'],
            'issuing_country' => ['nullable', 'string', 'size:2'],
            'id_number' => ['nullable', 'string', 'max:80'],
        ]);

        Guest::create([
            'tenant_id' => $property->tenant_id,
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'doc_type' => $data['doc_type'] ?? null,
            'issuing_country' => isset($data['issuing_country']) ? strtoupper($data['issuing_country']) : null,
            'id_number_encrypted' => $data['id_number'] ?? null,
        ]);

        return back()->with('success', __('flash.guest_created'));
    }

    public function uploadDocument(Request $request, int $guest): RedirectResponse
    {
        $property = Property::activeOrFail();
        $guest = Guest::query()->findOrFail($guest);
        abort_unless((int) $guest->tenant_id === (int) $property->tenant_id, 403);

        $data = $request->validate([
            'document_type' => ['required', 'in:PASSPORT,KTP,KITAS'],
            'retention_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
        ]);

        $tenant = Tenant::query()->findOrFail($property->tenant_id);
        $uploaded = $request->file('file');

        $this->complianceService->storeEncryptedDocument(
            tenant: $tenant,
            property: $property,
            guest: $guest,
            documentType: $data['document_type'],
            rawBytes: (string) file_get_contents($uploaded->getRealPath()),
            mimeType: $uploaded->getMimeType() ?: 'application/octet-stream',
            retentionDays: (int) ($data['retention_days'] ?? 30),
        );

        return back()->with('success', __('flash.document_stored'));
    }

    public function downloadDocument(GuestDocument $document): HttpResponse
    {
        $property = Property::activeOrFail();
        abort_unless((int) $document->tenant_id === (int) $property->tenant_id, 403);

        $rawBytes = $this->complianceService->readDecryptedDocument($document);

        return response($rawBytes, 200, [
            'Content-Type' => $document->mime_type ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="guest-' . $document->guest_id . '-' . strtolower($document->document_type) . '"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    public function purgeDocument(GuestDocument $document): RedirectResponse
    {
        $property = Property::activeOrFail();
        abort_unless((int) $document->tenant_id === (int) $property->tenant_id, 403);

        $this->complianceService->purgeSingleDocument($document);

        return back()->with('success', __('flash.document_purged'));
    }

    public function anonymize(int $guest): RedirectResponse
    {
        $property = Property::activeOrFail();
        $guest = Guest::query()->findOrFail($guest);
        abort_unless((int) $guest->tenant_id === (int) $property->tenant_id, 403);

        $this->complianceService->anonymizeGuestPii($guest);

        return back()->with('success', __('flash.guest_anonymized'));
    }

    public function generateApoa(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();

        $data = $request->validate([
            'report_date' => ['required', 'date'],
            'report_type' => ['required', 'in:APOA,CAKRAWASI'],
        ]);

        $reportDate = $data['report_date'];

        $reservations = Reservation::query()
            ->where('property_id', $property->id)
            ->whereDate('check_in_date', '<=', $reportDate)
            ->whereDate('check_out_date', '>=', $reportDate)
            ->whereIn('status', ['confirmed', 'checked_in'])
            ->get();

        $entries = [];
        foreach ($reservations as $res) {
            $roomNumber = DB::table('reservation_rooms')
                ->join('rooms', 'rooms.id', '=', 'reservation_rooms.room_id')
                ->where('reservation_rooms.reservation_id', $res->id)
                ->value('rooms.room_number') ?? 'UNASSIGNED';

            $guestIds = DB::table('reservation_guests')
                ->where('reservation_id', $res->id)
                ->pluck('guest_id')
                ->all();

            if (! empty($res->primary_guest_id)) {
                $guestIds[] = $res->primary_guest_id;
            }

            $guestIds = array_unique(array_filter($guestIds));
            if (empty($guestIds)) {
                continue;
            }

            $guests = Guest::query()->whereIn('id', $guestIds)->get();
            foreach ($guests as $guest) {
                if (empty($guest->nationality_code) && ! empty($guest->issuing_country)) {
                    $guest->nationality_code = $guest->issuing_country;
                }
                $entries[] = [
                    'guest' => $guest,
                    'room_number' => $roomNumber,
                    'check_in' => (string) $res->check_in_date,
                    'check_out' => (string) $res->check_out_date,
                ];
            }
        }

        $report = $this->complianceService->generateForeignGuestReport(
            property: $property,
            reportDate: $reportDate,
            reportType: $data['report_type'],
            roomGuestEntries: $entries,
        );

        return back()->with('success', __('flash.apoa_generated', ['type' => $report->report_type, 'date' => $reportDate, 'count' => $report->foreign_guest_count]));
    }

    public function downloadApoaJson(ApoaReport $report): StreamedResponse
    {
        $property = Property::activeOrFail();
        abort_unless((int) $report->property_id === (int) $property->id, 403);

        $filename = strtolower($report->report_type) . '-' . $report->report_date?->toDateString() . '.json';
        $payload = json_encode([
            'property' => $property->name,
            'report_type' => $report->report_type,
            'report_date' => $report->report_date?->toDateString(),
            'foreign_guest_count' => $report->foreign_guest_count,
            'guests' => $report->payload_snapshot ?? [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        return response()->streamDownload(static function () use ($payload): void {
            echo $payload;
        }, $filename, ['Content-Type' => 'application/json']);
    }
}
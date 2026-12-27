<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Folio;
use App\Models\HouseAccount;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * C10.3: who did what and when, for the owner. Reads the audit log of the whole group (the log is
 * kept per tenant), newest first, filtered by staff member, kind of action and dates in the active
 * property's time zone.
 */
class ActivityLogController extends Controller
{
    private const PER_PAGE = 50;

    /** Where staff can open the record an entry is about. */
    private const LINKS = [
        Reservation::class => '/reservations/%d',
        Guest::class => '/guests/%d',
        Folio::class => '/folios/%d',
        HouseAccount::class => '/house-accounts/%d',
    ];

    public function index(Request $request): Response
    {
        $property = Property::activeOrFail();
        $timezone = $property->timezone ?: 'Asia/Makassar';

        $data = $request->validate([
            'user_id' => ['nullable', 'integer'],
            'group' => ['nullable', 'string', 'max:40', 'regex:/^[a-z_]+$/'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $query = AuditLog::query()->orderByDesc('created_at')->orderByDesc('id');
        if (filled($data['user_id'] ?? null)) {
            $query->where('actor_id', (int) $data['user_id']);
        }
        if (filled($data['group'] ?? null)) {
            $query->where('action', 'like', $data['group'] . '.%');
        }
        if (filled($data['from'] ?? null)) {
            $query->where('created_at', '>=', CarbonImmutable::parse($data['from'], $timezone)->startOfDay()->utc());
        }
        if (filled($data['to'] ?? null)) {
            $query->where('created_at', '<', CarbonImmutable::parse($data['to'], $timezone)->addDay()->startOfDay()->utc());
        }

        $page = $query->paginate(self::PER_PAGE)->withQueryString();
        $entries = collect($page->items());
        $actors = User::query()
            ->whereIn('id', $entries->pluck('actor_id')->merge($entries->pluck('impersonator_id'))->filter()->unique())
            ->pluck('name', 'id');
        $targets = $this->targets($entries);

        $page->setCollection($entries->map(fn (AuditLog $entry): array => [
            'id' => $entry->id,
            'at' => $entry->created_at?->setTimezone($timezone)->format('Y-m-d H:i'),
            'action' => $entry->action,
            'group' => Str::before($entry->action, '.'),
            'actor_name' => $entry->actor_id ? ($actors[$entry->actor_id] ?? null) : null,
            'impersonator_name' => $entry->impersonator_id ? ($actors[$entry->impersonator_id] ?? null) : null,
            'target' => $targets[$entry->id] ?? null,
            'details' => $this->details($entry->metadata),
        ]));

        return Inertia::render('Settings/Activity', [
            'entries' => $page,
            'filters' => [
                'user_id' => isset($data['user_id']) ? (int) $data['user_id'] : null,
                'group' => $data['group'] ?? null,
                'from' => $data['from'] ?? null,
                'to' => $data['to'] ?? null,
            ],
            'staff' => User::query()
                ->where('tenant_id', $property->tenant_id)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name])
                ->values(),
            'groups' => AuditLog::query()
                ->select('action')
                ->distinct()
                ->pluck('action')
                ->map(fn (string $action): string => Str::before($action, '.'))
                ->unique()
                ->sort()
                ->values(),
        ]);
    }

    /**
     * @param  Collection<int, AuditLog>  $entries
     * @return array<int, array{label: string, url: ?string}>
     */
    private function targets(Collection $entries): array
    {
        $codes = Reservation::query()
            ->whereIn('id', $entries->where('auditable_type', Reservation::class)->pluck('auditable_id')->filter()->unique())
            ->pluck('confirmation_code', 'id');

        $targets = [];
        foreach ($entries as $entry) {
            if ($entry->auditable_type === null || $entry->auditable_id === null) {
                continue;
            }
            $id = (int) $entry->auditable_id;
            $label = $entry->auditable_type === Reservation::class && isset($codes[$id])
                ? (string) $codes[$id]
                : class_basename($entry->auditable_type) . ' #' . $id;
            $targets[$entry->id] = [
                'label' => $label,
                'url' => isset(self::LINKS[$entry->auditable_type]) ? sprintf(self::LINKS[$entry->auditable_type], $id) : null,
            ];
        }

        return $targets;
    }

    /**
     * A short, readable summary of what the entry recorded (first level of the metadata only).
     *
     * @param  array<string, mixed>|null  $metadata
     */
    private function details(?array $metadata): ?string
    {
        if ($metadata === null || $metadata === []) {
            return null;
        }

        $parts = [];
        foreach ($metadata as $key => $value) {
            $text = match (true) {
                is_bool($value) => $value ? 'yes' : 'no',
                is_scalar($value) => (string) $value,
                $value === null => '-',
                default => Str::limit((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 80),
            };
            $parts[] = str_replace('_', ' ', (string) $key) . ': ' . $text;
        }

        return Str::limit(implode(' · ', $parts), 300);
    }
}

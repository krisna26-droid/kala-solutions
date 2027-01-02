<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\LocalTime;
use App\Models\AuditLog;
use App\Models\MaintenanceTicket;
use App\Models\Property;
use App\Models\Room;
use App\Models\User;
use App\Services\Operations\MaintenanceService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * C6.2a: maintenance tickets for the active property. Anyone looking after rooms reports, triages
 * and resolves ordinary tickets; taking a room out of order (or releasing it) changes what can be
 * sold, so it needs operations access. Tickets are not tenant-scoped models, so every query here
 * is limited to the active property explicitly.
 */
class MaintenanceController extends Controller
{
    private const PAGE_SIZE = 25;

    /** Staff a ticket can be given to: everyone who looks after rooms. */
    private const ASSIGNABLE_ROLES = ['owner', 'manager', 'front_desk', 'housekeeping'];

    public function index(Request $request): Response
    {
        $property = Property::activeOrFail();
        $status = in_array($request->query('status'), ['open', 'resolved', 'all'], true) ? (string) $request->query('status') : 'open';

        $page = MaintenanceTicket::query()
            ->with(['room:id,room_number', 'reporter:id,name', 'assignee:id,name', 'resolver:id,name'])
            ->where('property_id', $property->id)
            ->when($status === 'open', fn ($q) => $q->whereIn('status', MaintenanceTicket::OPEN_STATUSES))
            ->when($status === 'resolved', fn ($q) => $q->where('status', 'resolved'))
            ->when($status === 'resolved', fn ($q) => $q->orderByDesc('resolved_at'))
            ->when($status !== 'resolved', fn ($q) => $q
                ->orderByRaw("CASE priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'medium' THEN 2 WHEN 'low' THEN 3 ELSE 4 END")
                ->orderBy('created_at'))
            ->orderBy('id')
            ->paginate(self::PAGE_SIZE)
            ->withQueryString();

        $tickets = collect($page->items())->map(fn (MaintenanceTicket $t): array => [
            'id' => $t->id,
            'room_id' => $t->room_id,
            'room_number' => $t->room?->room_number,
            'title' => $t->title,
            'description' => $t->description,
            'priority' => $t->priority,
            'status' => $t->status,
            'blocks_room' => (bool) $t->blocks_room,
            'out_of_service' => (bool) $t->out_of_service,
            'ooo_start_date' => $t->ooo_start_date?->toDateString(),
            'ooo_end_date' => $t->ooo_end_date?->toDateString(),
            'reported_by_name' => $t->reporter?->name,
            'assigned_to' => $t->assigned_to,
            'assigned_to_name' => $t->assignee?->name,
            'created_at' => LocalTime::format($t->created_at, $property),
            'resolved_at' => LocalTime::format($t->resolved_at, $property),
            'resolved_by_name' => $t->resolver?->name,
            'resolution_note' => $t->resolution_note,
        ])->values();

        // One pass over the property's tickets for the tab counts and what needs attention now.
        $all = MaintenanceTicket::query()
            ->where('property_id', $property->id)
            ->get(['id', 'room_id', 'status', 'priority', 'blocks_room', 'out_of_service']);
        $open = $all->whereIn('status', MaintenanceTicket::OPEN_STATUSES);

        return Inertia::render('Maintenance/Index', [
            'business_date' => CarbonImmutable::parse($property->current_business_date)->toDateString(),
            'filters' => ['status' => $status],
            'status_counts' => [
                'open' => $open->count(),
                'resolved' => $all->where('status', 'resolved')->count(),
                'all' => $all->count(),
            ],
            'summary' => [
                'urgent' => $open->where('priority', 'urgent')->count(),
                'high' => $open->where('priority', 'high')->count(),
                'rooms_out_of_order' => $open->where('blocks_room', true)->pluck('room_id')->unique()->count(),
                'rooms_out_of_service' => $open->where('out_of_service', true)->pluck('room_id')->unique()->count(),
            ],
            'tickets' => $tickets,
            'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'rooms' => Room::query()->where('property_id', $property->id)->where('is_active', true)->orderBy('room_number')->get(['id', 'room_number']),
            'staff' => $this->assignableStaff($property)->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name])->values(),
            'priorities' => MaintenanceTicket::PRIORITIES,
            'can_block_rooms' => self::canBlockRooms($request),
        ]);
    }

    public function store(Request $request, MaintenanceService $maintenance): RedirectResponse
    {
        abort_if($request->boolean('blocks_room') && ! self::canBlockRooms($request), 403);

        $property = Property::activeOrFail();
        $data = $request->validate([
            'room_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'priority' => ['required', Rule::in(MaintenanceTicket::PRIORITIES)],
            'assigned_to' => ['nullable', 'integer'],
            'blocks_room' => ['boolean'],
            // Out of service keeps the room on sale; out of order takes it off. A ticket is one or the other.
            'out_of_service' => ['boolean', Rule::prohibitedIf(fn () => $request->boolean('blocks_room') && $request->boolean('out_of_service'))],
            'ooo_start_date' => [Rule::requiredIf(fn () => $request->boolean('blocks_room')), 'nullable', 'date'],
            'ooo_end_date' => [Rule::requiredIf(fn () => $request->boolean('blocks_room')), 'nullable', 'date', 'after:ooo_start_date'],
        ]);

        $room = Room::query()->where('property_id', $property->id)->find((int) $data['room_id']);
        if ($room === null) {
            throw ValidationException::withMessages(['room_id' => __('errors.pick_room_of_property')]);
        }
        $assignee = $this->checkedAssignee($data, $property);

        try {
            $ticket = $maintenance->createTicket($room, [
                'title' => trim($data['title']),
                'description' => filled($data['description'] ?? null) ? trim((string) $data['description']) : null,
                'priority' => $data['priority'],
                'assigned_to' => $assignee?->id,
                'blocks_room' => (bool) ($data['blocks_room'] ?? false),
                'out_of_service' => (bool) ($data['out_of_service'] ?? false),
                'ooo_start_date' => $data['ooo_start_date'] ?? null,
                'ooo_end_date' => $data['ooo_end_date'] ?? null,
                'reported_by' => $request->user()->id,
            ]);
        } catch (DomainException $e) {
            return back()->withErrors(['maintenance' => $e->getMessage()])->withInput();
        }

        $this->audit($request, $ticket, 'maintenance.created', [
            'room_id' => $room->id,
            'priority' => $ticket->priority,
            'blocks_room' => (bool) $ticket->blocks_room,
            'out_of_service' => (bool) $ticket->out_of_service,
        ]);

        return back()->with('success', __('flash.ticket_created', ['room' => $room->room_number]));
    }

    /** Triage: priority, who fixes it, and whether work has started. Resolving is its own step. */
    public function update(int $ticket, Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = $this->find($ticket, $property);
        $this->ensureOpen($model);

        $data = $request->validate([
            'priority' => ['sometimes', Rule::in(MaintenanceTicket::PRIORITIES)],
            'assigned_to' => ['sometimes', 'nullable', 'integer'],
            'status' => ['sometimes', Rule::in(MaintenanceTicket::OPEN_STATUSES)],
        ]);

        $changes = [];
        if (array_key_exists('priority', $data)) {
            $changes['priority'] = $data['priority'];
        }
        if (array_key_exists('status', $data)) {
            $changes['status'] = $data['status'];
        }
        if (array_key_exists('assigned_to', $data)) {
            $changes['assigned_to'] = $this->checkedAssignee($data, $property)?->id;
        }

        $model->fill($changes);
        $changed = array_keys($model->getDirty());
        if ($changed === []) {
            return back()->with('success', __('flash.nothing_changed'));
        }
        $model->save();

        $this->audit($request, $model, 'maintenance.updated', ['fields' => $changed] + array_intersect_key($changes, array_flip($changed)));

        return back()->with('success', __('flash.ticket_updated'));
    }

    public function resolve(int $ticket, Request $request, MaintenanceService $maintenance): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = $this->find($ticket, $property);
        $this->ensureOpen($model);

        // Releasing an out-of-order room puts nights back on sale.
        abort_if($model->blocks_room && ! self::canBlockRooms($request), 403);

        $data = $request->validate(['resolution_note' => ['required', 'string', 'min:3', 'max:1000']]);

        $resolved = $maintenance->resolveTicket($model, (int) $request->user()->id, trim($data['resolution_note']));
        $this->audit($request, $resolved, 'maintenance.resolved', ['blocks_room' => (bool) $resolved->blocks_room]);

        return back()->with('success', __($resolved->blocks_room ? 'flash.ticket_resolved_room_reopened' : 'flash.ticket_resolved'));
    }

    private function find(int $ticket, Property $property): MaintenanceTicket
    {
        return MaintenanceTicket::query()
            ->where('tenant_id', $property->tenant_id)
            ->where('property_id', $property->id)
            ->findOrFail($ticket);
    }

    private function ensureOpen(MaintenanceTicket $ticket): void
    {
        if (! in_array($ticket->status, MaintenanceTicket::OPEN_STATUSES, true)) {
            throw ValidationException::withMessages(['ticket' => __('errors.ticket_resolved_history')]);
        }
    }

    private function checkedAssignee(array $data, Property $property): ?User
    {
        if (! filled($data['assigned_to'] ?? null)) {
            return null;
        }

        $assignee = $this->assignableStaff($property)->firstWhere('id', (int) $data['assigned_to']);
        if ($assignee === null) {
            throw ValidationException::withMessages(['assigned_to' => __('errors.ticket_assignee_invalid')]);
        }

        return $assignee;
    }

    /** @return Collection<int, User> */
    private function assignableStaff(Property $property): Collection
    {
        // The roles relation is limited to this tenant's team; whereHas does not throw for a missing role.
        return User::query()
            ->where('tenant_id', $property->tenant_id)
            ->whereHas('roles', fn ($q) => $q->whereIn('name', self::ASSIGNABLE_ROLES))
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    private function audit(Request $request, MaintenanceTicket $ticket, string $action, array $metadata): void
    {
        AuditLog::create([
            'tenant_id' => $ticket->tenant_id,
            'actor_id' => $request->user()->id,
            'action' => $action,
            'auditable_type' => MaintenanceTicket::class,
            'auditable_id' => $ticket->id,
            'metadata' => $metadata + ['property_id' => $ticket->property_id],
        ]);
    }

    private static function canBlockRooms(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && ((bool) $user->is_platform_admin || $user->can('manage_operations'));
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\HousekeepingTask;
use App\Models\MaintenanceTicket;
use App\Models\Property;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\User;
use App\Services\Operations\DailyHousekeepingPlanner;
use App\Services\Operations\HousekeepingService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HousekeepingController extends Controller
{
    /** Who cleans: staff with the housekeeping role. Who hands out rooms: front office staff. */
    private const HOUSEKEEPER_ROLE = 'housekeeping';

    public function index(Request $request): Response
    {
        $property = Property::activeOrFail();
        $businessDate = CarbonImmutable::parse($property->current_business_date)->toDateString();
        $canAssign = self::canAssign($request);

        // A room's current task: its open task (a turnover may date from an earlier day), otherwise
        // today's finished one, so the board shows who cleaned it.
        $current = HousekeepingTask::query()
            ->with('assignee:id,name')
            ->where('property_id', $property->id)
            ->where(fn ($q) => $q->whereIn('status', HousekeepingTask::OPEN_STATUSES)->orWhereDate('business_date', $businessDate))
            ->orderBy('id')
            ->get()
            ->groupBy('room_id')
            ->map(fn (Collection $tasks) => $tasks->whereIn('status', HousekeepingTask::OPEN_STATUSES)->last() ?? $tasks->last());

        $outOfService = MaintenanceTicket::outOfServiceRoomIds($property->id);
        $stays = $this->staysOn($property, $businessDate);
        $rooms = Room::query()
            ->with('roomType')
            ->where('property_id', $property->id)
            ->orderBy('room_number')
            ->get()
            ->map(function (Room $r) use ($current, $outOfService, $stays): array {
                $task = $current->get($r->id);

                return [
                    'id' => $r->id,
                    'room_number' => $r->room_number,
                    'room_type' => $r->roomType->name,
                    'floor' => $r->floor ?? '-',
                    'is_active' => (bool) $r->is_active,
                    'out_of_service' => in_array((int) $r->id, $outOfService, true),
                    'housekeeping_status' => $r->housekeeping_status,
                    'stay' => $stays[$r->id] ?? ['occupancy' => 'vacant', 'arriving' => false],
                    'task' => $task === null ? null : [
                        'id' => $task->id,
                        'status' => $task->status,
                        'task_type' => $task->task_type,
                        'business_date' => $task->business_date->toDateString(),
                        'assigned_to_user_id' => $task->assigned_to_user_id,
                        'assigned_to_name' => $task->assignee?->name,
                    ],
                ];
            });

        $myTasks = HousekeepingTask::query()
            ->with(['room.roomType', 'reservation:id,confirmation_code'])
            ->where('property_id', $property->id)
            ->where('assigned_to_user_id', $request->user()->id)
            ->where(fn ($q) => $q->whereIn('status', HousekeepingTask::OPEN_STATUSES)->orWhereDate('business_date', $businessDate))
            ->get()
            ->sortBy(fn (HousekeepingTask $t): string => (in_array($t->status, HousekeepingTask::OPEN_STATUSES, true) ? '0' : '1') . str_pad((string) $t->room?->room_number, 10, '0', STR_PAD_LEFT))
            ->map(fn (HousekeepingTask $t): array => [
                'id' => $t->id,
                'room_id' => $t->room_id,
                'room_number' => $t->room?->room_number ?? '-',
                'room_type' => $t->room?->roomType?->name,
                'housekeeping_status' => $t->room?->housekeeping_status,
                'status' => $t->status,
                'task_type' => $t->task_type,
                'business_date' => $t->business_date->toDateString(),
                'notes' => $t->notes,
                'confirmation_code' => $t->reservation?->confirmation_code,
            ])
            ->values();

        $tasks = HousekeepingTask::query()
            ->with(['room', 'assignee:id,name'])
            ->where('property_id', $property->id)
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(fn (HousekeepingTask $t): array => [
                'id' => $t->id,
                'room_number' => $t->room?->room_number ?? '-',
                'business_date' => $t->business_date->toDateString(),
                'status' => $t->status,
                'assigned_to_name' => $t->assignee?->name,
                'notes' => $t->notes,
            ]);

        return Inertia::render('Housekeeping/Index', [
            'business_date' => $businessDate,
            'can_assign' => $canAssign,
            'staff' => $canAssign ? $this->housekeepers($property)->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name])->values() : [],
            'my_tasks' => $myTasks,
            'rooms' => $rooms,
            'tasks' => $tasks,
        ]);
    }

    /**
     * What each room's stays ask of housekeeping on the business date. A guest in house is
     * "occupied", or "departing" once their last night is behind them; a confirmed guest whose stay
     * covers the date is "arriving" (also when due earlier and not here yet). Keyed by room id.
     *
     * @return array<int, array{occupancy: string, arriving: bool}>
     */
    private function staysOn(Property $property, string $businessDate): array
    {
        $lines = ReservationRoom::query()
            ->with('reservation:id,status')
            ->where('property_id', $property->id)
            ->where('status', 'active')
            ->whereNotNull('room_id')
            ->whereDate('check_in_date', '<=', $businessDate)
            ->whereHas('reservation', fn ($q) => $q->whereIn('status', ['checked_in', 'confirmed']))
            ->get(['id', 'reservation_id', 'room_id', 'check_in_date', 'check_out_date']);

        $stays = [];
        foreach ($lines as $line) {
            $out = $line->check_out_date->toDateString();
            $entry = $stays[$line->room_id] ?? ['occupancy' => 'vacant', 'arriving' => false];
            if ($line->reservation->status === 'checked_in') {
                $entry['occupancy'] = $out <= $businessDate ? 'departing' : ($entry['occupancy'] === 'departing' ? 'departing' : 'occupied');
            } elseif ($out > $businessDate) {
                $entry['arriving'] = true;
            }
            $stays[$line->room_id] = $entry;
        }

        return $stays;
    }

    public function updateStatus(int $room, Request $request, HousekeepingService $service): RedirectResponse
    {
        $room = Room::query()->where('property_id', Property::activeOrFail()->id)->findOrFail($room);
        $data = $request->validate(['status' => ['required', 'in:dirty,clean,inspected']]);

        $service->updateRoomStatus($room, $data['status'], (int) $request->user()->id);

        return back()->with('success', __('flash.hk_room_status', ['room' => $room->room_number, 'status' => __('hk_status.' . $data['status'])]));
    }

    /**
     * C6.1: hands rooms to a housekeeper (or takes them back with an empty user_id). A room keeps
     * one open task: an existing one is reassigned, otherwise one is opened for the business date.
     */
    public function assign(Request $request): RedirectResponse
    {
        abort_unless(self::canAssign($request), 403);

        $property = Property::activeOrFail();
        $data = $request->validate([
            'room_ids' => ['required', 'array', 'min:1', 'max:200'],
            'room_ids.*' => ['integer', 'distinct'],
            'user_id' => ['nullable', 'integer'],
        ]);

        $roomIds = array_values(array_unique(array_map('intval', $data['room_ids'])));
        $rooms = Room::query()->where('property_id', $property->id)->whereIn('id', $roomIds)->orderBy('room_number')->get();
        if ($rooms->count() !== count($roomIds)) {
            throw ValidationException::withMessages(['room_ids' => __('errors.hk_rooms_not_here')]);
        }

        $assignee = null;
        if (filled($data['user_id'] ?? null)) {
            $assignee = $this->housekeepers($property)->firstWhere('id', (int) $data['user_id']);
            if ($assignee === null) {
                throw ValidationException::withMessages(['user_id' => __('errors.hk_not_housekeeper')]);
            }
        }

        $businessDate = CarbonImmutable::parse($property->current_business_date)->toDateString();

        DB::transaction(function () use ($rooms, $assignee, $property, $businessDate): void {
            foreach ($rooms as $room) {
                $task = HousekeepingTask::query()
                    ->where('property_id', $property->id)
                    ->where('room_id', $room->id)
                    ->whereIn('status', HousekeepingTask::OPEN_STATUSES)
                    ->latest('id')
                    ->lockForUpdate()
                    ->first();

                if ($task !== null) {
                    $task->forceFill(['assigned_to_user_id' => $assignee?->id])->save();
                } elseif ($assignee !== null) {
                    HousekeepingTask::create([
                        'tenant_id' => $property->tenant_id,
                        'property_id' => $property->id,
                        'room_id' => $room->id,
                        'business_date' => $businessDate,
                        'status' => 'pending',
                        'assigned_to_user_id' => $assignee->id,
                    ]);
                }
            }
        });

        AuditLog::create([
            'tenant_id' => $property->tenant_id,
            'actor_id' => $request->user()->id,
            'action' => 'housekeeping.assigned',
            'auditable_type' => Property::class,
            'auditable_id' => $property->id,
            'metadata' => ['room_ids' => $rooms->pluck('id')->all(), 'user_id' => $assignee?->id, 'business_date' => $businessDate],
        ]);

        $numbers = $rooms->pluck('room_number')->implode(', ');

        return back()->with('success', $assignee !== null
            ? __('flash.hk_assigned', ['rooms' => $numbers, 'name' => $assignee->name])
            : __('flash.hk_unassigned', ['rooms' => $numbers]));
    }

    /** C6.1: the assigned housekeeper (or the desk) marks a room as being cleaned. */
    public function start(int $task, Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = HousekeepingTask::query()->where('property_id', $property->id)->findOrFail($task);

        abort_unless((int) $model->assigned_to_user_id === (int) $request->user()->id || self::canAssign($request), 403);

        if ($model->status !== 'pending') {
            throw ValidationException::withMessages(['task' => __('errors.hk_task_started')]);
        }

        $model->forceFill(['status' => 'in_progress'])->save();

        return back()->with('success', __('flash.hk_cleaning', ['room' => $model->room?->room_number ?? '']));
    }

    /** C6.2: (re)builds today's cleaning list; rooms already listed are left alone. */
    public function plan(Request $request, DailyHousekeepingPlanner $planner): RedirectResponse
    {
        abort_unless(self::canAssign($request), 403);

        $property = Property::activeOrFail();
        $opened = $planner->plan($property);

        return back()->with('success', __('flash.housekeeping_list_built', ['count' => $opened]));
    }

    /** C6.2: what was cleaned on a business day, by whom and when. */
    public function report(Request $request): Response
    {
        $property = Property::activeOrFail();
        $date = $this->reportDate($request, $property);

        return Inertia::render('Housekeeping/Report', ['date' => $date] + $this->reportData($property, $date));
    }

    public function reportCsv(Request $request): StreamedResponse
    {
        $property = Property::activeOrFail();
        $date = $this->reportDate($request, $property);
        $rows = $this->reportData($property, $date)['rows'];

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['room', 'type', 'task', 'status', 'housekeeper', 'completed'], ',', '"', '');
            foreach ($rows as $row) {
                fputcsv($out, [
                    $row['room_number'],
                    $row['room_type'],
                    $row['task_type'],
                    $row['status'],
                    $row['assigned_to_name'] ?? '',
                    $row['completed_at'] ?? '',
                ], ',', '"', '');
            }
            fclose($out);
        }, "housekeeping-{$property->code}-{$date}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function reportDate(Request $request, Property $property): string
    {
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);

        return $data['date'] ?? CarbonImmutable::parse($property->current_business_date)->toDateString();
    }

    /** @return array{rows: array<int, array<string, mixed>>, summary: array<string, mixed>} */
    private function reportData(Property $property, string $date): array
    {
        $timezone = $property->timezone ?: 'Asia/Makassar';
        $tasks = HousekeepingTask::query()
            ->with(['room.roomType', 'assignee:id,name'])
            ->where('property_id', $property->id)
            ->whereDate('business_date', $date)
            ->get()
            ->sortBy(fn (HousekeepingTask $t): string => str_pad((string) $t->room?->room_number, 10, '0', STR_PAD_LEFT) . '-' . str_pad((string) $t->id, 10, '0', STR_PAD_LEFT))
            ->values();

        $rows = $tasks->map(fn (HousekeepingTask $t): array => [
            'id' => $t->id,
            'room_number' => $t->room?->room_number ?? '-',
            'room_type' => $t->room?->roomType?->name,
            'task_type' => $t->task_type,
            'status' => $t->status,
            'assigned_to_name' => $t->assignee?->name,
            'completed_at' => $t->completed_at?->setTimezone($timezone)->format('H:i'),
            'notes' => $t->notes,
        ])->all();

        $done = $tasks->whereIn('status', HousekeepingTask::DONE_STATUSES);

        return [
            'rows' => $rows,
            'summary' => [
                'total' => $tasks->count(),
                'done' => $done->count(),
                'open' => $tasks->count() - $done->count(),
                'by_type' => collect(HousekeepingTask::TYPES)->mapWithKeys(fn (string $type): array => [$type => $tasks->where('task_type', $type)->count()])->all(),
                'by_housekeeper' => $tasks->whereNotNull('assigned_to_user_id')
                    ->groupBy('assigned_to_user_id')
                    ->map(fn (Collection $group): array => [
                        'name' => $group->first()->assignee?->name ?? '-',
                        'assigned' => $group->count(),
                        'done' => $group->whereIn('status', HousekeepingTask::DONE_STATUSES)->count(),
                    ])
                    ->sortBy('name')
                    ->values()
                    ->all(),
            ],
        ];
    }

    /** @return Collection<int, User> */
    private function housekeepers(Property $property): Collection
    {
        return User::query()
            ->where('tenant_id', $property->tenant_id)
            // whereHas instead of role(): the roles relation is already limited to this tenant's team,
            // and it does not throw when the role has not been created yet.
            ->whereHas('roles', fn ($q) => $q->where('name', self::HOUSEKEEPER_ROLE))
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    private static function canAssign(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && ((bool) $user->is_platform_admin || $user->can('manage_operations'));
    }
}

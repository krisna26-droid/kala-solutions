<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CashShift;
use App\Models\NightAuditRun;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Finance\BusinessDateMismatchException;
use App\Services\Finance\CashShiftService;
use App\Services\Finance\ManualNightAuditService;
use App\Services\Payments\PaymentLinkCanceller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CashAndAuditController extends Controller
{
    public function index(Request $request, CashShiftService $cash): Response
    {
        $property = Property::activeOrFail();

        $openShift = CashShift::query()
            ->where('property_id', $property->id)
            ->where('user_id', $request->user()->id)
            ->where('status', 'open')
            ->first();

        // Other cashiers' drawers and variances are finance's business; staff see their own.
        $canSeeAll = $request->user()->can('manage_finance') || (bool) $request->user()->is_platform_admin;
        $canRunAudit = $canSeeAll;

        $recentShifts = CashShift::query()
            ->where('property_id', $property->id)
            ->when(! $canSeeAll, fn ($q) => $q->where('user_id', $request->user()->id))
            ->latest('id')
            ->limit(10)
            ->get();

        $auditRuns = $canRunAudit
            ? NightAuditRun::query()->where('property_id', $property->id)->latest('id')->limit(10)->get()
            : collect();

        $names = User::query()
            ->whereIn('id', $recentShifts->pluck('user_id')->merge($auditRuns->pluck('run_by_user_id'))->filter()->unique())
            ->pluck('name', 'id');
        $userId = (int) $request->user()->id;

        return Inertia::render('Operations/CashAndAudit', [
            // While a shift is open its expected cash is worked out live, so the cashier sees the
            // cash taken so far instead of only the opening float.
            // Guests due to leave who are still checked in hold up the night audit.
            'pendingDepartures' => Reservation::query()
                ->with('primaryGuest')
                ->where('property_id', $property->id)
                ->where('status', 'checked_in')
                ->where('check_out_date', '<=', $property->current_business_date->toDateString())
                ->orderBy('check_out_date')
                ->orderBy('id')
                ->limit(50)
                ->get()
                ->map(fn (Reservation $r): array => [
                    'id' => $r->id,
                    'confirmation_code' => $r->confirmation_code,
                    'guest_name' => trim(($r->primaryGuest?->first_name ?? '') . ' ' . ($r->primaryGuest?->last_name ?? '')),
                    'check_out_date' => $r->check_out_date->toDateString(),
                ])
                ->values(),
            'openShift' => $openShift === null ? null : array_merge($openShift->toArray(), [
                'cash_collected_minor' => $cash->cashCollectedMinor($openShift),
                'expected_cash_minor' => $cash->expectedCashMinor($openShift),
            ]),
            'recentShifts' => $recentShifts->map(fn (CashShift $shift): array => [
                'id' => $shift->id,
                'business_date' => $shift->business_date->toDateString(),
                'status' => $shift->status,
                'cashier_name' => $names[$shift->user_id] ?? null,
                'opening_cash_minor' => (int) $shift->opening_cash_minor,
                // An open drawer has no stored expectation yet: it is worked out from the cash taken so far.
                'expected_cash_minor' => $shift->status === 'open' ? $cash->expectedCashMinor($shift) : $shift->expected_cash_minor,
                'actual_cash_minor' => $shift->actual_cash_minor,
                'variance_minor' => $shift->variance_minor,
                'opened_at' => $shift->opened_at?->toIso8601String(),
                'closed_at' => $shift->closed_at?->toIso8601String(),
                'notes' => $shift->notes,
                // Mirrors closeShift(): the cashier's own drawer, or any drawer for finance.
                'can_close' => $shift->status === 'open' && ((int) $shift->user_id === $userId || $canSeeAll),
            ])->values(),
            'auditRuns' => $auditRuns->map(fn (NightAuditRun $run): array => [
                'id' => $run->id,
                'business_date' => $run->business_date->toDateString(),
                'mode' => $run->mode,
                'run_by_name' => $names[$run->run_by_user_id] ?? null,
                'room_nights_posted' => $run->room_nights_posted,
                'no_shows_marked' => $run->no_shows_marked,
                'completed_at' => $run->completed_at?->toIso8601String(),
            ])->values(),
            'canRunAudit' => $canRunAudit,
            'businessDate' => $property->current_business_date->toDateString(),
        ]);
    }

    public function openShift(Request $request, CashShiftService $service): RedirectResponse
    {
        $data = $request->validate(['opening_cash_minor' => ['required', 'integer', 'min:0']]);
        $property = Property::activeOrFail();

        try {
            $service->openShift($property, (int) $request->user()->id, (int) $data['opening_cash_minor']);
            return back()->with('success', __('flash.shift_opened'));
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function closeShift(int $shift, Request $request, CashShiftService $service): RedirectResponse
    {
        $shift = CashShift::query()->where('property_id', Property::activeOrFail()->id)->findOrFail($shift);
        // A cashier closes their own drawer; closing someone else's is a supervisor's (finance) job.
        abort_unless(
            (int) $shift->user_id === (int) $request->user()->id || $request->user()->can('manage_finance') || (bool) $request->user()->is_platform_admin,
            403,
            'Hanya kasir pemilik shift atau staf keuangan yang dapat menutup shift ini.'
        );

        $data = $request->validate([
            'actual_cash_minor' => ['required', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:200'],
        ]);

        try {
            $service->closeShift($shift, (int) $data['actual_cash_minor'], $data['notes'] ?? null);
            return back()->with('success', __('flash.shift_closed'));
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function runNightAudit(Request $request, ManualNightAuditService $service): RedirectResponse
    {
        $property = Property::activeOrFail();
        $data = $request->validate(['business_date' => ['required', 'date_format:Y-m-d']]);

        try {
            $run = $service->run($property, (int) $request->user()->id, $data['business_date']);
            return back()->with('success', __('flash.night_audit_done', [
                'date' => $run->business_date->toDateString(),
                'nights' => $run->room_nights_posted,
                'no_shows' => $run->no_shows_marked,
            ])
                . PaymentLinkCanceller::openLinksWarning($run->openLinkReferences));
        } catch (BusinessDateMismatchException $e) {
            return back()->withErrors(['business_date' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}

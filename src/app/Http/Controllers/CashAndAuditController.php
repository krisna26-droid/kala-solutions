<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CashShift;
use App\Models\NightAuditRun;
use App\Models\Property;
use App\Services\Finance\CashShiftService;
use App\Services\Finance\ManualNightAuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CashAndAuditController extends Controller
{
    public function index(Request $request): Response
    {
        $property = Property::query()->firstOrFail();

        $openShift = CashShift::query()
            ->where('property_id', $property->id)
            ->where('user_id', $request->user()->id)
            ->where('status', 'open')
            ->first();

        $recentShifts = CashShift::query()
            ->where('property_id', $property->id)
            ->latest('id')
            ->limit(10)
            ->get();

        $auditRuns = NightAuditRun::query()
            ->where('property_id', $property->id)
            ->latest('id')
            ->limit(10)
            ->get();

        return Inertia::render('Operations/CashAndAudit', [
            'openShift' => $openShift,
            'recentShifts' => $recentShifts,
            'auditRuns' => $auditRuns,
        ]);
    }

    public function openShift(Request $request, CashShiftService $service): RedirectResponse
    {
        $data = $request->validate(['opening_cash_minor' => ['required', 'integer', 'min:0']]);
        $property = Property::query()->firstOrFail();

        try {
            $service->openShift($property, (int) $request->user()->id, (int) $data['opening_cash_minor']);
            return back()->with('success', 'Shift kasir berhasil dibuka.');
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function closeShift(CashShift $shift, Request $request, CashShiftService $service): RedirectResponse
    {
        $data = $request->validate([
            'actual_cash_minor' => ['required', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:200'],
        ]);

        try {
            $service->closeShift($shift, (int) $data['actual_cash_minor'], $data['notes'] ?? null);
            return back()->with('success', 'Shift kasir berhasil ditutup.');
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function runNightAudit(Request $request, ManualNightAuditService $service): RedirectResponse
    {
        $property = Property::query()->firstOrFail();

        try {
            $run = $service->run($property, (int) $request->user()->id);
            return back()->with('success', "Night Audit {$run->business_date->toDateString()} selesai ({$run->room_nights_posted} malam diposting, {$run->no_shows_marked} no-show).");
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}

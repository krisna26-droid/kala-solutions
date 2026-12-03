<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CashShift;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Property;
use App\Services\Finance\FolioService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class FolioController extends Controller
{
    public function show(Folio $folio, Request $request): Response
    {
        $folio->load(['reservation.primaryGuest', 'entries']);
        $openShift = CashShift::query()
            ->where('property_id', $folio->property_id)
            ->where('user_id', $request->user()->id)
            ->where('status', 'open')
            ->first();

        return Inertia::render('Folios/Show', [
            'folio' => [
                'id' => $folio->id,
                'folio_number' => $folio->folio_number,
                'currency_code' => $folio->currency_code,
                'status' => $folio->status,
                'balance_minor' => $folio->balanceMinor(),
                'reservation_code' => $folio->reservation->confirmation_code,
                'guest_name' => trim($folio->reservation->primaryGuest->first_name . ' ' . $folio->reservation->primaryGuest->last_name),
            ],
            'entries' => $folio->entries->map(fn (FolioEntry $e): array => [
                'id' => $e->id,
                'business_date' => $e->business_date->toDateString(),
                'entry_type' => $e->entry_type,
                'description' => $e->description,
                'amount_minor' => $e->amount_minor,
                'reversed_entry_id' => $e->reversed_entry_id,
                'reason' => $e->reason,
            ]),
            'hasOpenShift' => $openShift !== null,
        ]);
    }

    public function recordPayment(Folio $folio, Request $request, FolioService $folioService): RedirectResponse
    {
        $data = $request->validate([
            'method' => ['required', 'in:cash,edc'],
            'amount_minor' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:180'],
        ]);

        $property = Property::query()->findOrFail($folio->property_id);
        $shift = $data['method'] === 'cash'
            ? CashShift::query()->where('property_id', $property->id)->where('user_id', $request->user()->id)->where('status', 'open')->first()
            : null;

        try {
            $folioService->recordPayment(
                $folio,
                $data['method'],
                (int) $data['amount_minor'],
                $property->current_business_date->toDateString(),
                $shift,
                (int) $request->user()->id,
                $data['note'] ?? null
            );

            return back()->with('success', 'Pembayaran berhasil dicatat ke folio.');
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function reverse(FolioEntry $entry, Request $request, FolioService $folioService): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:200'],
        ]);

        try {
            $folioService->reverseEntry($entry, $data['reason'], (int) $request->user()->id);
            return back()->with('success', 'Entri reversal berhasil dicatat (append-only).');
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}

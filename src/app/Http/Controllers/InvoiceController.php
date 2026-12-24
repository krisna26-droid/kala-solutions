<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Controllers\BillingIdentityController as Identity;
use App\Models\Folio;
use App\Models\Invoice;
use App\Models\Property;
use App\Services\Finance\InvoiceService;
use App\Services\Finance\InvoiceStateException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** C4.4: issuing, reading and voiding invoices of the active property (finance staff). */
class InvoiceController extends Controller
{
    public function store(int $folio, Request $request, InvoiceService $invoices): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Folio::query()->where('property_id', $property->id)->findOrFail($folio);

        $data = $request->validate([
            'bill_to' => ['required', 'in:guest,company'],
            'company_name' => ['nullable', 'required_if:bill_to,company', 'string', 'max:150'],
            'company_address' => ['nullable', 'string', 'max:500'],
            'company_tax_id' => ['nullable', 'string', 'max:30', 'regex:/^[0-9.\-\s]+$/', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! in_array(strlen(preg_replace('/\D/', '', (string) $value)), [15, 16], true)) {
                    $fail('NPWP harus 15 atau 16 digit.');
                }
            }],
            'company_email' => ['nullable', 'email', 'max:150'],
        ], [
            'company_name.required_if' => 'Nama perusahaan wajib diisi untuk invoice atas nama perusahaan.',
            'company_tax_id.regex' => 'NPWP hanya boleh berisi angka, titik, dan tanda minus.',
        ]);

        $billTo = $data['bill_to'] === 'company'
            ? [
                'type' => 'company',
                'name' => trim($data['company_name']),
                'address' => self::clean($data['company_address'] ?? null),
                'tax_id' => self::clean($data['company_tax_id'] ?? null),
                'email' => self::clean($data['company_email'] ?? null),
            ]
            : ['type' => 'guest'];

        try {
            $invoice = $invoices->issue($model, $billTo, (int) $request->user()->id);
        } catch (InvoiceStateException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        return back()->with('success', __('flash.invoice_issued', ['number' => $invoice->number]));
    }

    /** The invoice exactly as issued; the logo is the property's current one. */
    public function show(int $invoice): View
    {
        $property = Property::activeOrFail();
        $model = Invoice::query()->where('property_id', $property->id)->findOrFail($invoice);

        $doc = $model->document;
        if ($model->isVoid()) {
            $doc['void'] = [
                'at' => $model->voided_at?->copy()->setTimezone($property->timezone ?: 'UTC')->format('d/m/Y H:i'),
                'reason' => $model->void_reason,
            ];
        }

        return view('invoices.folio', ['doc' => $doc, 'logoDataUri' => Identity::logoDataUri($property)]);
    }

    public function void(int $invoice, Request $request, InvoiceService $invoices): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = Invoice::query()->where('property_id', $property->id)->findOrFail($invoice);

        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']], [
            'reason.required' => 'Alasan pembatalan invoice wajib diisi.',
        ]);

        try {
            $invoices->void($model, $data['reason'], (int) $request->user()->id);
        } catch (InvoiceStateException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        return back()->with('success', __('flash.invoice_voided', ['number' => $model->number]));
    }

    private static function clean(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}

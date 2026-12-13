<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Property;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * C4.3: what invoices and receipts print about the property: legal name, address, contacts, tax
 * number (NPWP), a footer (payment instructions, terms) and a logo. Owner only (manage_settings).
 */
class BillingIdentityController extends Controller
{
    /** Logos live on the private disk (the persisted storage volume) and are never served directly. */
    public const LOGO_DISK = 'local';

    private const TEXT_FIELDS = ['legal_name', 'address', 'phone', 'billing_email', 'tax_id', 'invoice_footer'];

    /** @return array<string, mixed> */
    public static function settingsData(Property $property): array
    {
        return [
            'legal_name' => $property->legal_name,
            'address' => $property->address,
            'phone' => $property->phone,
            'billing_email' => $property->billing_email,
            'tax_id' => $property->tax_id,
            'invoice_footer' => $property->invoice_footer,
            'has_logo' => $property->logo_path !== null && Storage::disk(self::LOGO_DISK)->exists($property->logo_path),
        ];
    }

    public function update(Request $request): RedirectResponse
    {
        $property = Property::activeOrFail();

        $data = $request->validate([
            'legal_name' => ['nullable', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:500'],
            'phone' => ['nullable', 'string', 'max:40', 'regex:/^[0-9+()\-.\s]+$/'],
            'billing_email' => ['nullable', 'email', 'max:150'],
            // NPWP: 15 digits (old format) or 16 digits (NIK-based), punctuation allowed.
            'tax_id' => ['nullable', 'string', 'max:30', 'regex:/^[0-9.\-\s]+$/', function (string $attribute, mixed $value, \Closure $fail): void {
                $digits = strlen(preg_replace('/\D/', '', (string) $value));
                if (! in_array($digits, [15, 16], true)) {
                    $fail('NPWP harus 15 atau 16 digit.');
                }
            }],
            'invoice_footer' => ['nullable', 'string', 'max:1000'],
            'logo' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:512', 'dimensions:max_width=2000,max_height=2000'],
            'remove_logo' => ['sometimes', 'boolean'],
        ], [
            'tax_id.regex' => 'NPWP hanya boleh berisi angka, titik, dan tanda minus.',
            'phone.regex' => 'Nomor telepon hanya boleh berisi angka, spasi, +, (, ), titik, dan tanda minus.',
            'logo.mimes' => 'Logo harus berupa gambar PNG, JPG, atau WEBP.',
            'logo.max' => 'Ukuran logo paling besar 512 KB.',
        ]);

        $before = $property->only([...self::TEXT_FIELDS, 'logo_path']);
        $values = [];
        foreach (self::TEXT_FIELDS as $field) {
            $value = isset($data[$field]) ? trim((string) $data[$field]) : null;
            $values[$field] = $value === '' ? null : $value;
        }

        $oldLogo = $property->logo_path;
        $newLogo = $oldLogo;
        if ($request->hasFile('logo')) {
            $file = $request->file('logo');
            $extension = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension());
            $newLogo = $file->storeAs("properties/{$property->id}", 'logo-' . Str::lower(Str::random(12)) . '.' . $extension, self::LOGO_DISK);
        } elseif ((bool) ($data['remove_logo'] ?? false)) {
            $newLogo = null;
        }

        $property->update($values + ['logo_path' => $newLogo]);

        if ($oldLogo !== null && $oldLogo !== $newLogo) {
            Storage::disk(self::LOGO_DISK)->delete($oldLogo);
        }

        AuditLog::create([
            'tenant_id' => $property->tenant_id,
            'actor_id' => $request->user()?->id,
            'action' => 'property.billing_identity_updated',
            'auditable_type' => Property::class,
            'auditable_id' => $property->id,
            'metadata' => ['before' => $before, 'after' => $property->only([...self::TEXT_FIELDS, 'logo_path'])],
        ]);

        return back()->with('success', 'Identitas invoice disimpan.');
    }

    /** The logo as a data URI for printed documents, or null when there is none. */
    public static function logoDataUri(Property $property): ?string
    {
        if ($property->logo_path === null || ! Storage::disk(self::LOGO_DISK)->exists($property->logo_path)) {
            return null;
        }

        $mime = match (strtolower(pathinfo($property->logo_path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            default => null,
        };

        return $mime === null ? null : 'data:' . $mime . ';base64,' . base64_encode((string) Storage::disk(self::LOGO_DISK)->get($property->logo_path));
    }
}

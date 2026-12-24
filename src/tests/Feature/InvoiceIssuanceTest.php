<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Folio;
use App\Models\Guest;
use App\Models\Invoice;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Finance\FolioService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C4.4: issued invoices. The printed folio changed every time it was opened and carried only the
 * folio number, so there was no invoice a company could book against: no sequential number, no
 * fixed content, no way to bill a company instead of the guest. Finance now issues an invoice:
 * it gets the property's next number for the year, freezes what it says, can be made out to a
 * company with its tax number, and can only be voided with a reason, never edited or renumbered.
 */
class InvoiceIssuanceTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'invoice-issue-token';

    private Tenant $tenant;

    private Property $property;

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Invoices Co', 'slug' => 'kala-invoices-' . Str::random(4), 'status' => 'active']);
        $this->property = $this->property('KLU');
        $this->finance = $this->staff('finance');
    }

    private function property(string $code): Property
    {
        return Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala ' . $code,
            'code' => $code . Str::upper(Str::random(2)),
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-10',
        ]);
    }

    private function staff(string $role): User
    {
        $user = new User;
        $user->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => ucfirst($role),
            'email' => $role . '.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();

        return $this->grantRole($user, $role);
    }

    /** A folio owing 1,500,000 for a Spa charge. */
    private function folio(?Property $property = null): Folio
    {
        $property ??= $this->property;

        return app(TenantContext::class)->runAs($this->tenant, function () use ($property): Folio {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Komang', 'last_name' => 'Tamu', 'email' => 'komang@guest.test']);
            $reservation = Reservation::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $property->id,
                'confirmation_code' => $property->code . '-' . Str::upper(Str::random(6)),
                'primary_guest_id' => $guest->id,
                'status' => 'checked_in',
                'check_in_date' => '2026-12-08',
                'check_out_date' => '2026-12-11',
                'currency_code' => 'IDR',
                'estimated_total_minor' => 1_500_000,
                'source' => 'direct',
            ]);
            $service = app(FolioService::class);
            $folio = $service->getOrCreatePrimaryFolio($reservation);
            $service->postAddonCharge($folio, 'Spa', 1_500_000, '2026-12-09', false);

            return $folio;
        });
    }

    private function send(string $uri, array $payload = [], ?User $as = null, ?Property $property = null)
    {
        return $this->actingAs($as ?? $this->finance)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => ($property ?? $this->property)->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function issue(Folio $folio, array $payload = ['bill_to' => 'guest'], ?User $as = null, ?Property $property = null)
    {
        return $this->send("/folios/{$folio->id}/invoices", $payload, $as, $property);
    }

    private function invoicesOf(Folio $folio)
    {
        return Invoice::withoutGlobalScopes()->where('folio_id', $folio->id)->orderBy('id')->get();
    }

    private function openInvoice(Invoice $invoice, ?Property $property = null)
    {
        return $this->actingAs($this->finance)
            ->withSession(['active_property_id' => ($property ?? $this->property)->id])
            ->get("/invoices/{$invoice->id}");
    }

    public function test_invoices_are_numbered_in_sequence_per_property_and_year(): void
    {
        $first = $this->folio();
        $second = $this->folio();

        $this->issue($first)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->issue($second)->assertSessionHasNoErrors();

        $code = $this->property->code;
        $this->assertSame("INV-{$code}-2026-00001", $this->invoicesOf($first)->sole()->number);
        $this->assertSame("INV-{$code}-2026-00002", $this->invoicesOf($second)->sole()->number);

        // Another property keeps its own count.
        $other = $this->property('OTH');
        $elsewhere = $this->folio($other);
        $this->issue($elsewhere, property: $other)->assertSessionHasNoErrors();
        $this->assertSame("INV-{$other->code}-2026-00001", $this->invoicesOf($elsewhere)->sole()->number);

        $invoice = $this->invoicesOf($first)->sole();
        $this->assertSame('issued', $invoice->status);
        $this->assertSame(1_500_000, (int) $invoice->total_minor);
        $this->assertSame(1_500_000, (int) $invoice->balance_minor);
        $this->assertSame('Komang Tamu', $invoice->bill_to_name);
        $this->assertSame((int) $this->finance->id, (int) $invoice->issued_by_user_id);
        $this->assertTrue(AuditLog::withoutGlobalScopes()->where('action', 'invoice.issued')->where('auditable_id', $invoice->id)->exists());
    }

    public function test_an_invoice_can_be_made_out_to_a_company_and_does_not_change_afterwards(): void
    {
        $folio = $this->folio();

        $this->issue($folio, [
            'bill_to' => 'company',
            'company_name' => 'PT Wisata Nusantara',
            'company_address' => "Jl. Sudirman 1\nJakarta",
            'company_tax_id' => '02.345.678.9-012.000',
            'company_email' => 'ap@wisata.test',
        ])->assertSessionHasNoErrors();
        $invoice = $this->invoicesOf($folio)->sole();

        // A later charge on the folio does not alter what was issued.
        app(TenantContext::class)->runAs($this->tenant, fn () => app(FolioService::class)->postAddonCharge($folio, 'Laundry', 200_000, '2026-12-10', false));

        $this->openInvoice($invoice)->assertOk()
            ->assertSee($invoice->number)
            ->assertSee('PT Wisata Nusantara')
            ->assertSee('02.345.678.9-012.000')
            ->assertSee('Jl. Sudirman 1')
            ->assertSee('1.500.000')
            ->assertDontSee('Laundry')
            ->assertDontSee('1.700.000');
    }

    public function test_one_live_invoice_per_folio_and_numbers_are_never_reused(): void
    {
        $folio = $this->folio();
        $this->issue($folio)->assertSessionHasNoErrors();
        $first = $this->invoicesOf($folio)->sole();

        $this->issue($folio)->assertSessionHasErrors('invoice');
        $this->assertCount(1, $this->invoicesOf($folio));

        $this->send("/invoices/{$first->id}/void", ['reason' => ''])->assertSessionHasErrors('reason');
        $this->send("/invoices/{$first->id}/void", ['reason' => 'Wrong company name'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $first->refresh();
        $this->assertSame('void', $first->status);
        $this->assertSame('Wrong company name', $first->void_reason);
        $this->assertNotNull($first->voided_at);
        $this->send("/invoices/{$first->id}/void", ['reason' => 'Again'])->assertSessionHasErrors('invoice');

        $this->issue($folio)->assertSessionHasNoErrors();
        $this->assertSame('INV-' . $this->property->code . '-2026-00002', $this->invoicesOf($folio)->last()->number);

        // The voided invoice stays readable and says so.
        $this->openInvoice($first)->assertOk()->assertSee('BATAL')->assertSee('Wrong company name');
    }

    public function test_company_details_are_checked(): void
    {
        $folio = $this->folio();

        $this->issue($folio, ['bill_to' => 'company'])->assertSessionHasErrors('company_name');
        $this->issue($folio, ['bill_to' => 'company', 'company_name' => 'PT X', 'company_tax_id' => '123'])->assertSessionHasErrors('company_tax_id');
        $this->issue($folio, ['bill_to' => 'company', 'company_name' => 'PT X', 'company_email' => 'nope'])->assertSessionHasErrors('company_email');
        $this->issue($folio, ['bill_to' => 'someone'])->assertSessionHasErrors('bill_to');

        $this->assertCount(0, $this->invoicesOf($folio));
    }

    public function test_invoices_stay_within_finance_and_the_active_property(): void
    {
        $folio = $this->folio();
        $other = $this->property('OTH');
        $elsewhere = $this->folio($other);
        $this->issue($elsewhere, property: $other)->assertSessionHasNoErrors();
        $foreign = $this->invoicesOf($elsewhere)->sole();

        $this->issue($folio, as: $this->staff('front_desk'))->assertForbidden();
        $this->issue($elsewhere)->assertNotFound();
        $this->openInvoice($foreign)->assertNotFound();
        $this->send("/invoices/{$foreign->id}/void", ['reason' => 'Not mine'])->assertNotFound();

        $this->assertCount(0, $this->invoicesOf($folio));
        $this->assertSame('issued', $foreign->fresh()->status);
    }

    public function test_the_folio_page_lists_its_invoices(): void
    {
        $folio = $this->folio();
        $this->issue($folio)->assertSessionHasNoErrors();
        $invoice = $this->invoicesOf($folio)->sole();

        $this->actingAs($this->finance)->withSession(['active_property_id' => $this->property->id])
            ->get("/folios/{$folio->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('invoices', 1)
                ->where('invoices.0.id', $invoice->id)
                ->where('invoices.0.number', $invoice->number)
                ->where('invoices.0.status', 'issued')
                ->where('invoices.0.bill_to_name', 'Komang Tamu')
                ->where('can_issue_invoice', false));
    }

    public function test_refusals_and_results_follow_the_language_the_staff_picked(): void
    {
        $folio = $this->folio();
        $number = 'INV-' . $this->property->code . '-2026-00001';
        $post = fn (string $locale) => $this->actingAs($this->finance)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id, 'locale' => $locale])
            ->post("/folios/{$folio->id}/invoices", ['_token' => self::TOKEN, 'bill_to' => 'guest'], ['X-CSRF-TOKEN' => self::TOKEN]);

        $post('en')->assertSessionHasNoErrors()->assertSessionHas('success', "Invoice {$number} issued.");
        $post('en')->assertSessionHasErrors(['invoice' => "This folio already has invoice {$number}. Void it first if it must be issued again."]);
        $post('id')->assertSessionHasErrors(['invoice' => "Folio ini sudah punya invoice {$number}. Batalkan dulu bila perlu diterbitkan ulang."]);
    }
}

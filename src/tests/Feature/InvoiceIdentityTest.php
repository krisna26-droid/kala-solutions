<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Folio;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\TaxRule;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Finance\FolioService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C4.3: invoices and receipts that carry the property's identity. The printed folio showed only the
 * property's name and internal code, raw entry type codes and English-only labels, so it could not
 * be handed to a guest or a company as an invoice. The owner now records the legal name, address,
 * contacts, tax number (NPWP), a footer and a logo; the document shows them, names each line in
 * plain words, sums service charge and tax, and calls itself a receipt once the folio is settled.
 */
class InvoiceIdentityTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'invoice-identity-token';

    private Tenant $tenant;

    private Property $property;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Invoice Co', 'slug' => 'kala-invoice-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Ubud',
            'code' => 'IV' . Str::upper(Str::random(3)),
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-10',
        ]);
        TaxRule::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'SVC',
            'name' => 'Service 10%',
            'rate_bps' => 1000,
            'is_compound' => false,
            'is_inclusive' => false,
            'calculation_order' => 1,
            'is_active' => true,
        ]);
        $this->owner = $this->staff('owner');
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

    private function identity(array $overrides = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post('/settings/billing-identity', ['_token' => self::TOKEN] + $overrides + [
                'legal_name' => 'PT Kala Ubud Hospitality',
                'address' => "Jl. Raya Ubud No. 8\nGianyar, Bali 80571",
                'phone' => '+62 361 975 000',
                'billing_email' => 'billing@kalaubud.test',
                'tax_id' => '01.234.567.8-901.000',
                'invoice_footer' => 'Transfer ke BCA 123-456-7890 a.n. PT Kala Ubud Hospitality',
            ], ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    /** An in-house folio with Spa 1,000,000 + service 100,000 and a 300,000 EDC payment. */
    private function folio(): Folio
    {
        return app(TenantContext::class)->runAs($this->tenant, function (): Folio {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Putu', 'last_name' => 'Invoice', 'email' => 'putu@guest.test']);
            $reservation = Reservation::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'confirmation_code' => $this->property->code . '-' . Str::upper(Str::random(6)),
                'primary_guest_id' => $guest->id,
                'status' => 'checked_in',
                'check_in_date' => '2026-12-08',
                'check_out_date' => '2026-12-11',
                'currency_code' => 'IDR',
                'estimated_total_minor' => 3_000_000,
                'source' => 'direct',
            ]);
            $service = app(FolioService::class);
            $folio = $service->getOrCreatePrimaryFolio($reservation);
            $service->postAddonCharge($folio, 'Spa', 1_000_000, '2026-12-09', true);
            $service->recordPayment($folio, 'edc', 300_000, '2026-12-10');

            return $folio;
        });
    }

    private function invoice(Folio $folio)
    {
        return $this->actingAs($this->owner)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/folios/{$folio->id}/invoice")
            ->assertOk();
    }

    public function test_the_owner_records_the_billing_identity(): void
    {
        $this->identity()->assertSessionHasNoErrors()->assertSessionHas('success');

        $property = $this->property->fresh();
        $this->assertSame('PT Kala Ubud Hospitality', $property->legal_name);
        $this->assertSame("Jl. Raya Ubud No. 8\nGianyar, Bali 80571", $property->address);
        $this->assertSame('01.234.567.8-901.000', $property->tax_id);
        $this->assertSame('billing@kalaubud.test', $property->billing_email);

        $this->actingAs($this->owner)->withSession(['active_property_id' => $this->property->id])
            ->get('/settings')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('billingIdentity.legal_name', 'PT Kala Ubud Hospitality')
                ->where('billingIdentity.tax_id', '01.234.567.8-901.000')
                ->where('billingIdentity.has_logo', false));
    }

    public function test_a_logo_is_stored_privately_replaced_and_removed(): void
    {
        $this->identity(['logo' => UploadedFile::fake()->image('logo.png', 300, 100)])->assertSessionHasNoErrors();
        $first = $this->property->fresh()->logo_path;
        $this->assertNotNull($first);
        Storage::disk('local')->assertExists($first);

        $this->identity(['logo' => UploadedFile::fake()->image('logo2.jpg', 300, 100)])->assertSessionHasNoErrors();
        $second = $this->property->fresh()->logo_path;
        $this->assertNotSame($first, $second);
        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($second);

        $this->identity(['remove_logo' => 1])->assertSessionHasNoErrors();
        $this->assertNull($this->property->fresh()->logo_path);
        Storage::disk('local')->assertMissing($second);
    }

    public function test_bad_input_is_refused(): void
    {
        $this->identity(['tax_id' => 'ABC'])->assertSessionHasErrors('tax_id');
        $this->identity(['tax_id' => '12345'])->assertSessionHasErrors('tax_id');
        $this->identity(['billing_email' => 'not-an-email'])->assertSessionHasErrors('billing_email');
        $this->identity(['logo' => UploadedFile::fake()->create('logo.pdf', 20, 'application/pdf')])->assertSessionHasErrors('logo');
        $this->identity(['logo' => UploadedFile::fake()->image('huge.png', 300, 100)->size(900)])->assertSessionHasErrors('logo');

        $this->assertNull($this->property->fresh()->legal_name);
    }

    public function test_only_the_owner_changes_the_identity(): void
    {
        $this->identity(['legal_name' => 'PT Fake'], $this->staff('manager'))->assertForbidden();
        $this->identity(['legal_name' => 'PT Fake'], $this->staff('finance'))->assertForbidden();

        $this->assertNull($this->property->fresh()->legal_name);
    }

    public function test_the_invoice_carries_the_identity_and_reads_in_plain_words(): void
    {
        $this->identity(['logo' => UploadedFile::fake()->image('logo.png', 300, 100)])->assertSessionHasNoErrors();
        $folio = $this->folio();

        $this->invoice($folio)
            ->assertSee('PT Kala Ubud Hospitality')
            ->assertSee('Jl. Raya Ubud No. 8')
            ->assertSee('01.234.567.8-901.000')
            ->assertSee('billing@kalaubud.test')
            ->assertSee('Transfer ke BCA 123-456-7890')
            ->assertSee('data:image/png;base64,', false)
            ->assertSee('INVOICE')
            ->assertDontSee('KUITANSI')
            // Line types in words, not codes; service charge summed; what is still owed.
            ->assertSee('Service charge')
            ->assertSee('Pembayaran EDC')
            ->assertDontSee('payment_edc')
            ->assertSee('1.100.000')
            ->assertSee('800.000');
    }

    public function test_a_settled_folio_prints_as_a_receipt(): void
    {
        $folio = $this->folio();
        app(TenantContext::class)->runAs($this->tenant, fn () => app(FolioService::class)->recordPayment($folio, 'edc', 800_000, '2026-12-10'));
        $folio->forceFill(['status' => 'closed'])->save();

        // Without an identity the property name stands in and no tax number line is printed.
        $this->invoice($folio)
            ->assertSee('KUITANSI')
            ->assertSee('Kala Ubud')
            ->assertDontSee('NPWP');
    }

    public function test_identity_text_is_escaped(): void
    {
        $this->identity(['legal_name' => '<script>alert(1)</script>PT Aman'])->assertSessionHasNoErrors();

        $this->invoice($this->folio())
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('PT Aman');
    }
}

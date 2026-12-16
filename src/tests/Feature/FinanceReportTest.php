<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C7.2: finance report over a date range. Per business date: net revenue by kind with the taxable
 * base, money received and refunded per payment method, and the net money in; totals over the range
 * and a CSV export for the accountant. C7.2b: every payment, refund and reversed payment one by one,
 * to reconcile the cash drawer, EDC slips and Xendit settlements.
 */
class FinanceReportTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Finance', 'slug' => 'kala-fin-' . Str::random(4), 'status' => 'active']);
        $this->property = $this->property('FIN');
    }

    private function property(string $prefix): Property
    {
        return Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala ' . $prefix,
            'code' => $prefix . '-' . Str::upper(Str::random(4)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-11',
        ]);
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function folioFor(Property $property): Folio
    {
        return $this->asTenant(function () use ($property): Folio {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Tamu', 'last_name' => Str::random(5)]);
            $reservation = Reservation::create([
                'tenant_id' => $this->tenant->id, 'property_id' => $property->id, 'confirmation_code' => 'FIN' . Str::upper(Str::random(6)),
                'primary_guest_id' => $guest->id, 'status' => 'checked_out',
                'check_in_date' => '2026-12-09', 'check_out_date' => '2026-12-11', 'currency_code' => 'IDR',
                'estimated_total_minor' => 0, 'source' => 'direct',
            ]);

            return Folio::create([
                'tenant_id' => $this->tenant->id, 'property_id' => $property->id, 'reservation_id' => $reservation->id,
                'folio_number' => 'F-' . Str::upper(Str::random(8)), 'currency_code' => 'IDR', 'status' => 'open',
            ]);
        });
    }

    private function postEntry(Folio $folio, string $date, string $type, int $amount, ?FolioEntry $reverses = null, ?FolioEntry $parent = null): FolioEntry
    {
        return $this->asTenant(fn (): FolioEntry => FolioEntry::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $folio->property_id, 'folio_id' => $folio->id,
            'business_date' => $date, 'entry_type' => $type, 'description' => $type, 'amount_minor' => $amount,
            'currency_code' => 'IDR', 'reversed_entry_id' => $reverses?->id, 'parent_entry_id' => $parent?->id,
        ]));
    }

    private function viewer(string $role): User
    {
        return $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), $role);
    }

    private function signedIn(string $role): static
    {
        return $this->actingAs($this->viewer($role))->withSession(['active_property_id' => $this->property->id]);
    }

    private function seedTwoDays(): void
    {
        $folio = $this->folioFor($this->property);

        // 9 Dec: a night with service charge and tax, part paid in cash.
        $night = $this->postEntry($folio, '2026-12-09', 'room_charge', 1_000_000);
        $this->postEntry($folio, '2026-12-09', 'service_charge', 50_000, parent: $night);
        $this->postEntry($folio, '2026-12-09', 'tax', 110_000, parent: $night);
        $this->postEntry($folio, '2026-12-09', 'payment_cash', -500_000);

        // 10 Dec: a discounted add-on, a cash refund, EDC, and an online payment that was reversed.
        $pickup = $this->postEntry($folio, '2026-12-10', 'addon', 200_000);
        $this->postEntry($folio, '2026-12-10', 'discount', -50_000, parent: $pickup);
        $this->postEntry($folio, '2026-12-10', 'refund_cash', 100_000);
        $this->postEntry($folio, '2026-12-10', 'payment_edc', -800_000);
        $online = $this->postEntry($folio, '2026-12-10', 'payment_online', -300_000);
        $this->postEntry($folio, '2026-12-10', 'reversal', 300_000, reverses: $online);
        $this->postEntry($folio, '2026-12-10', 'transfer_out', -40_000);

        // Another property of the same tenant never shows up.
        $other = $this->folioFor($this->property('OTH'));
        $this->postEntry($other, '2026-12-10', 'room_charge', 9_000_000);
        $this->postEntry($other, '2026-12-10', 'payment_cash', -9_000_000);
    }

    public function test_finance_report_shows_revenue_tax_base_and_money_per_method_by_day(): void
    {
        $this->seedTwoDays();

        $this->signedIn('finance')->get('/reports/finance?from=2026-12-08&to=2026-12-10')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Reports/Finance')
                ->where('report.from', '2026-12-08')
                ->where('report.to', '2026-12-10')
                ->where('report.currency_code', 'IDR')
                ->has('report.days', 3)
                ->where('report.days.0.date', '2026-12-08')
                ->where('report.days.0.revenue.total', 0)
                ->where('report.days.1.date', '2026-12-09')
                ->where('report.days.1.revenue.room', 1_000_000)
                ->where('report.days.1.revenue.service_charge', 50_000)
                ->where('report.days.1.revenue.tax', 110_000)
                ->where('report.days.1.revenue.total', 1_160_000)
                ->where('report.days.1.taxable_base', 1_000_000)
                ->where('report.days.1.received.cash', 500_000)
                ->where('report.days.1.payments.total', 500_000)
                ->where('report.days.2.revenue.addon', 200_000)
                ->where('report.days.2.revenue.discount', -50_000)
                ->where('report.days.2.revenue.total', 150_000)
                ->where('report.days.2.taxable_base', 150_000)
                ->where('report.days.2.received.edc', 800_000)
                ->where('report.days.2.received.online', 0)
                ->where('report.days.2.refunds.cash', 100_000)
                ->where('report.days.2.payments.cash', -100_000)
                ->where('report.days.2.payments.total', 700_000)
                ->where('report.totals.revenue.total', 1_310_000)
                ->where('report.totals.taxable_base', 1_150_000)
                ->where('report.totals.received.total', 1_300_000)
                ->where('report.totals.refunds.total', 100_000)
                ->where('report.totals.payments.total', 1_200_000));
    }

    public function test_default_range_is_month_to_date_up_to_the_last_closed_day(): void
    {
        $this->signedIn('manager')->get('/reports/finance')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('report.from', '2026-12-01')
                ->where('report.to', '2026-12-10')
                ->has('report.days', 10)
                ->where('business_date', '2026-12-11'));
    }

    public function test_range_is_validated(): void
    {
        $this->signedIn('owner')->get('/reports/finance?from=2026-12-10&to=2026-12-12')->assertSessionHasErrors('to');
        $this->signedIn('owner')->get('/reports/finance?from=2026-12-10&to=2026-12-09')->assertSessionHasErrors('from');
        $this->signedIn('owner')->get('/reports/finance?from=2026-08-01&to=2026-12-10')->assertSessionHasErrors('from');
        $this->signedIn('owner')->get('/reports/finance/export?from=2026-12-10&to=2026-12-12')->assertSessionHasErrors('to');
    }

    public function test_only_finance_roles_can_open_it(): void
    {
        $this->signedIn('front_desk')->get('/reports/finance')->assertForbidden();
        $this->signedIn('housekeeping')->get('/reports/finance/export')->assertForbidden();
        $this->signedIn('owner')->get('/reports/finance')->assertOk();
    }

    public function test_csv_export_has_a_row_per_day_and_a_total(): void
    {
        $this->seedTwoDays();

        $response = $this->signedIn('finance')->get('/reports/finance/export?from=2026-12-09&to=2026-12-10')->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('finance-', (string) $response->headers->get('Content-Disposition'));

        $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", $response->streamedContent()))));
        $this->assertCount(4, $rows); // header, two days, total
        $this->assertSame('Date', $rows[0][0]);
        $this->assertSame(['2026-12-09', '1000000', '0', '0', '50000', '110000', '1160000', '1000000'], array_slice($rows[1], 0, 8));
        $this->assertSame('TOTAL', $rows[3][0]);
        $this->assertContains('1310000', $rows[3]);
        $this->assertContains('1200000', $rows[3]);
        $this->assertStringNotContainsString('9000000', $response->streamedContent());
    }

    /** The cash payment of 9 Dec, posted by a named cashier at 10:15 local time. */
    private function stampCashPayment(): void
    {
        $cashier = User::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Kasir Satu']);
        DB::table('folio_entries')
            ->where('property_id', $this->property->id)->where('entry_type', 'payment_cash')
            ->update(['posted_by_user_id' => $cashier->id, 'created_at' => '2026-12-09 02:15:00']);
    }

    public function test_every_payment_refund_and_reversed_payment_is_listed(): void
    {
        $this->seedTwoDays();
        $this->stampCashPayment();

        $this->signedIn('finance')->get('/reports/finance?from=2026-12-09&to=2026-12-10')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('method', null)
                ->has('transactions', 5)
                ->where('transactions.0.business_date', '2026-12-09')
                ->where('transactions.0.posted_at', '2026-12-09 10:15')
                ->where('transactions.0.method', 'cash')
                ->where('transactions.0.kind', 'payment')
                ->where('transactions.0.amount_minor', 500_000)
                ->where('transactions.0.posted_by', 'Kasir Satu')
                ->where('transactions.0.guest_name', fn ($name) => str_starts_with((string) $name, 'Tamu '))
                ->where('transactions.0.confirmation_code', fn ($code) => str_starts_with((string) $code, 'FIN'))
                ->where('transactions.0.folio_number', fn ($number) => str_starts_with((string) $number, 'F-'))
                ->where('transactions.1.method', 'cash')
                ->where('transactions.1.kind', 'refund')
                ->where('transactions.1.amount_minor', -100_000)
                ->where('transactions.2.method', 'edc')
                ->where('transactions.2.amount_minor', 800_000)
                ->where('transactions.3.method', 'online')
                ->where('transactions.3.kind', 'payment')
                ->where('transactions.3.amount_minor', 300_000)
                ->where('transactions.4.method', 'online')
                ->where('transactions.4.kind', 'reversal')
                ->where('transactions.4.amount_minor', -300_000));
    }

    public function test_the_list_can_be_narrowed_to_one_method_without_changing_the_totals(): void
    {
        $this->seedTwoDays();

        $this->signedIn('finance')->get('/reports/finance?from=2026-12-09&to=2026-12-10&method=online')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('method', 'online')
                ->has('transactions', 2)
                ->where('transactions.0.kind', 'payment')
                ->where('transactions.1.kind', 'reversal')
                ->where('report.totals.revenue.total', 1_310_000)
                ->where('report.totals.payments.total', 1_200_000));

        $this->signedIn('finance')->get('/reports/finance?method=crypto')->assertSessionHasErrors('method');
    }

    public function test_payments_export_lists_the_transactions_of_the_range(): void
    {
        $this->seedTwoDays();
        $this->stampCashPayment();

        $response = $this->signedIn('finance')->get('/reports/finance/payments/export?from=2026-12-09&to=2026-12-10&method=cash')->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('payments-', (string) $response->headers->get('Content-Disposition'));

        $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", $response->streamedContent()))));
        $this->assertCount(3, $rows); // header, cash payment, cash refund
        $this->assertSame(['2026-12-09', '2026-12-09 10:15', 'cash', 'payment', '500000'], array_slice($rows[1], 0, 5));
        $this->assertContains('Kasir Satu', $rows[1]);
        $this->assertSame(['cash', 'refund', '-100000'], array_slice($rows[2], 2, 3));
        $this->assertStringNotContainsString('9000000', $response->streamedContent());

        $this->signedIn('front_desk')->get('/reports/finance/payments/export')->assertForbidden();
    }
}

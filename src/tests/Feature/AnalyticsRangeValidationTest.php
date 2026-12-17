<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C7.1c: the analytics dates came straight from the query string. A malformed date ended in a server
 * error and any range, however long, was computed day by day. The range is now checked like the
 * finance report: real dates, start not after end, end not after the business date, at most 92 days.
 */
class AnalyticsRangeValidationTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Range', 'slug' => 'kala-rng-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala RNG',
            'code' => 'RNG-' . Str::upper(Str::random(4)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-11',
        ]);
    }

    private function signedIn(): static
    {
        $user = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), 'finance');

        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id]);
    }

    public function test_a_valid_range_and_the_default_still_work(): void
    {
        $this->signedIn()->get('/reports/analytics?start_date=2026-12-01&end_date=2026-12-11')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('report.start_date', '2026-12-01')
                ->where('report.end_date', '2026-12-11')
                ->has('report.daily', 11));

        $this->signedIn()->get('/reports/analytics')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('report.start_date', '2026-12-05')
                ->where('report.end_date', '2026-12-11'));
    }

    public function test_malformed_dates_are_refused_instead_of_failing(): void
    {
        $this->signedIn()->get('/reports/analytics?start_date=abc&end_date=2026-12-10')->assertSessionHasErrors('start_date');
        $this->signedIn()->get('/reports/analytics?start_date=2026-12-01&end_date=2026-13-40')->assertSessionHasErrors('end_date');
        $this->signedIn()->get('/reports/analytics/export?start_date=abc')->assertSessionHasErrors('start_date');
    }

    public function test_the_range_must_be_in_order_closed_and_bounded(): void
    {
        $this->signedIn()->get('/reports/analytics?start_date=2026-12-10&end_date=2026-12-01')->assertSessionHasErrors('start_date');
        $this->signedIn()->get('/reports/analytics?start_date=2026-12-10&end_date=2026-12-12')->assertSessionHasErrors('end_date');
        $this->signedIn()->get('/reports/analytics?start_date=1900-01-01&end_date=2026-12-10')->assertSessionHasErrors('start_date');
        $this->signedIn()->get('/reports/analytics/export?start_date=2026-01-01&end_date=2026-12-10')->assertSessionHasErrors('start_date');
    }
}

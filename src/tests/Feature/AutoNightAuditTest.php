<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\NightAuditRun;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C5.3: a property can let the night audit run on its own at its night audit hour, so the
 * business day still closes when nobody is at the desk at 2 a.m. It only ever closes the day that
 * just ended; a property that fell further behind is left for staff to audit by hand.
 */
class AutoNightAuditTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'auto-audit-token';

    private Tenant $tenant;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Auto', 'slug' => 'kala-auto-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Auto Audit',
            'code' => 'AUT' . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
            'current_business_date' => '2026-12-10',
            'night_audit_hour' => 2,
        ]);
    }

    private function enable(): void
    {
        $this->property->forceFill(['auto_night_audit' => true])->save();
    }

    private function runs()
    {
        return NightAuditRun::withoutGlobalScopes()->where('property_id', $this->property->id)->get();
    }

    public function test_it_stays_off_until_the_owner_switches_it_on(): void
    {
        $this->assertFalse($this->property->fresh()->auto_night_audit);

        $this->travelTo('2026-12-10 18:30:00'); // 02:30 on 11 December in Bali
        $this->artisan('pms:auto-night-audit')->assertSuccessful();

        $this->assertCount(0, $this->runs());
        $this->assertSame('2026-12-10', $this->property->fresh()->current_business_date->toDateString());
    }

    public function test_it_closes_the_day_at_the_night_audit_hour_once(): void
    {
        $this->enable();

        $this->travelTo('2026-12-10 17:30:00'); // 01:30 local: too early
        $this->artisan('pms:auto-night-audit')->assertSuccessful();
        $this->assertCount(0, $this->runs());

        $this->travelTo('2026-12-10 18:30:00'); // 02:30 local
        $this->artisan('pms:auto-night-audit')->assertSuccessful();
        $this->artisan('pms:auto-night-audit')->assertSuccessful();

        $run = $this->runs()->sole();
        $this->assertSame('auto', $run->mode);
        $this->assertSame('2026-12-10', $run->business_date->toDateString());
        $this->assertNull($run->run_by_user_id);
        $this->assertSame('2026-12-11', $this->property->fresh()->current_business_date->toDateString());
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'night_audit.completed')->count());
    }

    public function test_a_property_more_than_a_day_behind_is_left_to_staff(): void
    {
        $this->enable();

        $this->travelTo('2026-12-12 18:30:00'); // 02:30 on 13 December: three days behind
        $this->artisan('pms:auto-night-audit')
            ->expectsOutputToContain($this->property->code)
            ->assertSuccessful();

        $this->assertCount(0, $this->runs());
        $this->assertSame('2026-12-10', $this->property->fresh()->current_business_date->toDateString());
    }

    public function test_suspended_tenants_are_skipped(): void
    {
        $this->enable();
        $this->tenant->forceFill(['status' => 'suspended'])->save();

        $this->travelTo('2026-12-10 18:30:00');
        $this->artisan('pms:auto-night-audit')->assertSuccessful();

        $this->assertCount(0, $this->runs());
    }

    public function test_the_owner_switches_it_on_in_settings(): void
    {
        $owner = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), 'owner');

        $this->actingAs($owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post('/settings/property', [
                '_token' => self::TOKEN,
                'name' => 'Kala Auto Audit',
                'timezone' => 'Asia/Makassar',
                'currency_code' => 'IDR',
                'night_audit_hour' => 3,
                'auto_night_audit' => true,
            ], ['X-CSRF-TOKEN' => self::TOKEN])
            ->assertSessionHasNoErrors();

        $fresh = $this->property->fresh();
        $this->assertTrue($fresh->auto_night_audit);
        $this->assertSame(3, $fresh->night_audit_hour);

        $this->actingAs($owner)->withSession(['active_property_id' => $this->property->id])
            ->get('/settings')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('property.auto_night_audit', true));
    }

    public function test_the_scheduler_checks_every_fifteen_minutes(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) ($event->command ?? ''), 'pms:auto-night-audit'));

        $this->assertNotNull($event, 'Expected pms:auto-night-audit to be scheduled.');
        $this->assertSame('*/15 * * * *', $event->expression);
    }
}

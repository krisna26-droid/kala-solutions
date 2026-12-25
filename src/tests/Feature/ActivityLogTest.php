<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C10.3: the owner sees who did what and when across the group: every audited action with its
 * staff member, filtered by person, kind of action and date. Signing in and out is recorded too.
 */
class ActivityLogTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'activity-token';

    private Tenant $tenant;

    private Property $property;

    private User $owner;

    private User $desk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Activity', 'slug' => 'kala-act-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Activity',
            'code' => 'ACT' . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
            'current_business_date' => '2026-12-10',
        ]);
        $this->owner = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Ayu Owner']), 'owner');
        $this->desk = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Made Desk', 'email' => 'made@kala.test', 'password' => Hash::make('desk-password')]), 'front_desk');
    }

    private function log(?User $actor, string $action, string $at, array $extra = []): AuditLog
    {
        $entry = new AuditLog(array_merge([
            'tenant_id' => $this->tenant->id,
            'actor_id' => $actor?->id,
            'action' => $action,
            'metadata' => ['note' => $action],
        ], $extra));
        $entry->created_at = $at;
        $entry->save();

        return $entry;
    }

    private function page(User $user, array $query = [])
    {
        return $this->actingAs($user)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/settings/activity' . ($query === [] ? '' : '?' . http_build_query($query)));
    }

    public function test_the_owner_sees_who_did_what_newest_first(): void
    {
        $reservation = app(TenantContext::class)->runAs($this->tenant, function (): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Wayan', 'last_name' => 'Act']);

            return Reservation::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'confirmation_code' => 'ACT-001',
                'primary_guest_id' => $guest->id,
                'status' => 'checked_in',
                'check_in_date' => '2026-12-10',
                'check_out_date' => '2026-12-12',
            ]);
        });
        $this->log($this->desk, 'reservation.checked_in', '2026-12-10 03:00:00', ['auditable_type' => Reservation::class, 'auditable_id' => $reservation->id]);
        $this->log(null, 'night_audit.completed', '2026-12-10 18:00:00');

        $other = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Other', 'slug' => 'other-' . Str::random(4), 'status' => 'active']);
        $this->log(null, 'reservation.created', '2026-12-10 05:00:00', ['tenant_id' => $other->id]);

        $this->page($this->owner)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Settings/Activity')
                ->has('entries.data', 2)
                ->where('entries.data.0.action', 'night_audit.completed')
                ->where('entries.data.0.actor_name', null)
                ->where('entries.data.0.at', '2026-12-11 02:00')
                ->where('entries.data.1.action', 'reservation.checked_in')
                ->where('entries.data.1.group', 'reservation')
                ->where('entries.data.1.actor_name', 'Made Desk')
                ->where('entries.data.1.at', '2026-12-10 11:00')
                ->where('entries.data.1.target.label', 'ACT-001')
                ->where('entries.data.1.target.url', "/reservations/{$reservation->id}")
                ->has('staff', 2)
                ->has('groups'));
    }

    public function test_details_keep_their_structure_so_the_page_can_translate_them(): void
    {
        $this->log($this->desk, 'guest.flags_updated', '2026-12-10 03:00:00', [
            'auditable_type' => Guest::class,
            'auditable_id' => 7,
            'metadata' => ['fields' => ['is_vip'], 'is_vip' => true, 'property_id' => $this->property->id, 'reason' => str_repeat('x', 500)],
        ]);

        $this->page($this->owner)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('entries.data.0.details.fields', ['is_vip'])
                ->where('entries.data.0.details.is_vip', true)
                ->missing('entries.data.0.details.property_id')
                ->where('entries.data.0.details.reason', fn (string $reason): bool => mb_strlen($reason) <= 163)
                ->where('entries.data.0.target.type', 'Guest')
                ->where('entries.data.0.target.id', 7)
                ->where('currency_code', $this->property->currency_code ?? 'IDR'));
    }

    public function test_every_recorded_action_has_a_name_in_both_languages(): void
    {
        $actions = [];
        foreach (File::allFiles(app_path()) as $file) {
            $code = $file->getContents();
            if (! str_contains($code, 'AuditLog') && ! str_contains($code, 'SignInAudit')) {
                continue;
            }
            preg_match_all("/'((?:allotment|auth|catalog_item|folio|guest|housekeeping|invoice|maintenance|market_segment|night_audit|payment|platform|promo_code|property|rate_plan|rates|reservation|room_type|security|settings|staff)\\.[a-z_.]+)'/", $code, $matches);
            $actions = array_merge($actions, $matches[1]);
        }
        $actions = array_unique($actions);
        $this->assertGreaterThan(70, count($actions));

        foreach (['en', 'id'] as $locale) {
            $names = json_decode(File::get(resource_path("js/i18n/{$locale}.json")), true)['activity'];
            foreach ($actions as $action) {
                $this->assertIsString(data_get($names['actions'], $action), "{$locale}: {$action} has no name");
                $this->assertArrayHasKey(Str::before($action, '.'), $names['groups'], "{$locale}: {$action} has no group name");
            }
        }
    }

    public function test_entries_are_filtered_by_person_kind_and_local_date(): void
    {
        $this->log($this->desk, 'reservation.checked_in', '2026-12-09 17:00:00'); // 10 Dec 01:00 in Bali
        $this->log($this->desk, 'folio.entry_reversed', '2026-12-10 05:00:00');
        $this->log($this->owner, 'reservation.created', '2026-12-10 06:00:00');
        $this->log($this->owner, 'settings.tax_mode_updated', '2026-12-11 06:00:00');

        $this->page($this->owner, ['user_id' => $this->desk->id])
            ->assertInertia(fn (AssertableInertia $page) => $page->has('entries.data', 2));
        $this->page($this->owner, ['group' => 'reservation'])
            ->assertInertia(fn (AssertableInertia $page) => $page->has('entries.data', 2));
        $this->page($this->owner, ['from' => '2026-12-10', 'to' => '2026-12-10'])
            ->assertInertia(fn (AssertableInertia $page) => $page->has('entries.data', 3)
                ->where('filters.from', '2026-12-10'));
        $this->page($this->owner, ['user_id' => $this->desk->id, 'group' => 'folio'])
            ->assertInertia(fn (AssertableInertia $page) => $page->has('entries.data', 1)->where('entries.data.0.action', 'folio.entry_reversed'));

        $this->page($this->owner, ['from' => 'nope'])->assertSessionHasErrors('from');
        $this->page($this->owner, ['from' => '2026-12-11', 'to' => '2026-12-10'])->assertSessionHasErrors('to');
    }

    public function test_the_list_is_paged(): void
    {
        foreach (range(1, 55) as $i) {
            $this->log($this->desk, 'housekeeping.status_updated', '2026-12-10 0' . ($i % 10) . ':00:00');
        }

        $this->page($this->owner)->assertInertia(fn (AssertableInertia $page) => $page
            ->has('entries.data', 50)
            ->where('entries.total', 55));
        $this->page($this->owner, ['page' => 2])->assertInertia(fn (AssertableInertia $page) => $page->has('entries.data', 5));
    }

    public function test_only_the_owner_reads_the_activity(): void
    {
        $this->page($this->desk)->assertForbidden();
        $this->page($this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), 'manager'))->assertForbidden();
    }

    public function test_signing_in_and_out_is_recorded(): void
    {
        $this->withSession(['_token' => self::TOKEN])
            ->post('/login', ['_token' => self::TOKEN, 'email' => 'made@kala.test', 'password' => 'desk-password'], ['X-CSRF-TOKEN' => self::TOKEN])
            ->assertRedirect();
        $this->assertAuthenticatedAs($this->desk);

        $this->withSession(['_token' => self::TOKEN])
            ->post('/logout', ['_token' => self::TOKEN], ['X-CSRF-TOKEN' => self::TOKEN])
            ->assertRedirect('/login');

        $actions = AuditLog::withoutGlobalScopes()->where('actor_id', $this->desk->id)->orderBy('id')->pluck('action')->all();
        $this->assertSame(['auth.signed_in', 'auth.signed_out'], $actions);
        $signIn = AuditLog::withoutGlobalScopes()->where('action', 'auth.signed_in')->sole();
        $this->assertSame($this->tenant->id, (int) $signIn->tenant_id);
        $this->assertArrayHasKey('ip', $signIn->metadata);
        $this->assertArrayNotHasKey('password', $signIn->metadata);
    }
}

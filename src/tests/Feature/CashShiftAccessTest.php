<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CashShift;
use App\Models\Property;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Front desk takes cash at check-out only with an open cash shift, but could not open one: the
 * shift pages needed finance access. Front desk now runs its own drawer; closing another
 * cashier's drawer stays with finance, and shifts and room statuses of another property are
 * out of reach.
 */
class CashShiftAccessTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'cash-shift-token';

    private Tenant $tenant;

    private Property $main;

    private Property $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Cash Co', 'slug' => 'kala-cash-' . Str::random(4), 'status' => 'active']);
        $this->main = Property::create(['tenant_id' => $this->tenant->id, 'name' => 'Kala Main', 'code' => 'CM' . Str::upper(Str::random(3)), 'current_business_date' => '2026-12-10']);
        $this->branch = Property::create(['tenant_id' => $this->tenant->id, 'name' => 'Kala Branch', 'code' => 'CB' . Str::upper(Str::random(3)), 'current_business_date' => '2026-12-10']);
    }

    private function staff(string $role): User
    {
        $user = new User;
        $user->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => ucfirst(str_replace('_', ' ', $role)),
            'email' => $role . '.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();

        return $this->grantRole($user, $role);
    }

    private function submit(User $user, string $uri, array $payload = [])
    {
        return $this->actingAs($user)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->main->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function shiftOf(User $user, ?Property $property = null): CashShift
    {
        return CashShift::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'property_id' => ($property ?? $this->main)->id,
            'user_id' => $user->id,
            'business_date' => '2026-12-10',
            'status' => 'open',
            'opening_cash_minor' => 500_000,
            'opened_at' => now(),
        ]);
    }

    private function shiftStatus(CashShift $shift): string
    {
        return (string) CashShift::withoutGlobalScopes()->whereKey($shift->id)->value('status');
    }

    public function test_front_desk_opens_and_closes_its_own_cash_shift(): void
    {
        $frontDesk = $this->staff('front_desk');

        $this->submit($frontDesk, '/cash-shifts/open', ['opening_cash_minor' => 300_000])->assertSessionHas('success');
        $shift = CashShift::withoutGlobalScopes()->where('user_id', $frontDesk->id)->firstOrFail();
        $this->assertSame('open', $shift->status);
        $this->assertSame($this->main->id, (int) $shift->property_id);

        $this->submit($frontDesk, "/cash-shifts/{$shift->id}/close", ['actual_cash_minor' => 300_000])->assertSessionHas('success');
        $this->assertSame('closed', $this->shiftStatus($shift));
    }

    public function test_front_desk_sees_the_cash_page_with_only_its_own_shifts_and_no_night_audit(): void
    {
        $frontDesk = $this->staff('front_desk');
        $colleague = $this->staff('front_desk');
        $mine = $this->shiftOf($frontDesk);
        $this->shiftOf($colleague);

        $this->actingAs($frontDesk)
            ->withSession(['active_property_id' => $this->main->id])
            ->get('/cash-audit')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Operations/CashAndAudit')
                ->where('openShift.id', $mine->id)
                ->has('recentShifts', 1)
                ->where('recentShifts.0.id', $mine->id)
                ->where('canRunAudit', false)
                ->has('auditRuns', 0));

        $this->submit($frontDesk, '/night-audit/run', ['business_date' => '2026-12-10'])->assertForbidden();
    }

    public function test_front_desk_cannot_close_a_colleagues_shift_but_finance_can(): void
    {
        $frontDesk = $this->staff('front_desk');
        $colleagueShift = $this->shiftOf($this->staff('front_desk'));

        $this->submit($frontDesk, "/cash-shifts/{$colleagueShift->id}/close", ['actual_cash_minor' => 500_000])->assertForbidden();
        $this->assertSame('open', $this->shiftStatus($colleagueShift));

        $this->submit($this->staff('finance'), "/cash-shifts/{$colleagueShift->id}/close", ['actual_cash_minor' => 480_000])->assertSessionHas('success');
        $this->assertSame('closed', $this->shiftStatus($colleagueShift));
        $this->assertSame(-20_000, (int) CashShift::withoutGlobalScopes()->whereKey($colleagueShift->id)->value('variance_minor'));
    }

    public function test_a_shift_of_another_property_is_not_found(): void
    {
        $owner = $this->staff('owner');
        $branchShift = $this->shiftOf($owner, $this->branch);

        $this->submit($owner, "/cash-shifts/{$branchShift->id}/close", ['actual_cash_minor' => 500_000])->assertNotFound();

        $this->assertSame('open', $this->shiftStatus($branchShift));
    }

    public function test_room_status_of_another_property_cannot_be_changed(): void
    {
        $housekeeper = $this->staff('housekeeping');
        $make = function (Property $property): Room {
            $type = RoomType::create(['tenant_id' => $this->tenant->id, 'property_id' => $property->id, 'code' => 'STD', 'name' => 'Standard', 'max_occupancy' => 2, 'base_rate_minor' => 500_000]);

            return Room::create(['tenant_id' => $this->tenant->id, 'property_id' => $property->id, 'room_type_id' => $type->id, 'room_number' => '101', 'housekeeping_status' => 'dirty']);
        };
        $mainRoom = $make($this->main);
        $branchRoom = $make($this->branch);

        $this->submit($housekeeper, "/housekeeping/rooms/{$branchRoom->id}/status", ['status' => 'clean'])->assertNotFound();
        $this->assertSame('dirty', Room::withoutGlobalScopes()->whereKey($branchRoom->id)->value('housekeeping_status'));

        $this->submit($housekeeper, "/housekeeping/rooms/{$mainRoom->id}/status", ['status' => 'clean'])->assertSessionHas('success');
        $this->assertSame('clean', Room::withoutGlobalScopes()->whereKey($mainRoom->id)->value('housekeeping_status'));
    }

    public function test_refusals_follow_the_language_the_staff_picked(): void
    {
        $frontDesk = $this->staff('front_desk');
        $this->shiftOf($frontDesk);
        $open = fn (string $locale) => $this->actingAs($frontDesk)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->main->id, 'locale' => $locale])
            ->post('/cash-shifts/open', ['_token' => self::TOKEN, 'opening_cash_minor' => 300_000], ['X-CSRF-TOKEN' => self::TOKEN]);

        $open('en')->assertSessionHas('error', 'You already have an open cash shift in this property.');
        $open('id')->assertSessionHas('error', 'Anda sudah punya shift kas yang terbuka di properti ini.');
    }
}

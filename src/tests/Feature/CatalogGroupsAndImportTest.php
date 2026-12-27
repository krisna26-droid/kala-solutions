<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CatalogItem;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Items keep the hotel's own group (Surf Session, Rental, Merchandise...) and SKU next to the
 * category that decides their taxes, and the catalog can be brought over from a CSV: a preview
 * says what each row will do, then the same file is imported with a tax category per group.
 */
class CatalogGroupsAndImportTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const HEADER = 'ID,Type,SKU,Name,Category,Price,Stock,Reorder';

    private Tenant $tenant;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Items', 'slug' => 'kala-items-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Items',
            'code' => 'KIT' . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
            'current_business_date' => '2026-12-10',
            'night_audit_hour' => 2,
        ]);
    }

    private function as(string $role): static
    {
        $user = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), $role);

        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id]);
    }

    /** @param list<string> $lines */
    private function csv(array $lines): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('items.csv', "\u{FEFF}" . self::HEADER . "\n" . implode("\n", $lines) . "\n");
    }

    /** @return list<string> */
    private function cloudbedsLines(): array
    {
        return [
            '967872,Services,N/A,Airport Pick Up,Transport,"Rp510.000,00",N/A,N/A',
            '320272,Services,N/A,Additional Surf School,Surf Session,"Rp800.000,00",N/A,N/A',
            '801047,Product,PR-001,Private Surf Session,Surf Session,"Rp1.000.000,00",N/A,N/A',
            '875789,Meal plan - All inclusive,N/A,Resto Bill,Meal Plan,Free,N/A,N/A',
            '918300,Services,N/A,Laundry,Laundry,"Rp60.000,00",N/A,N/A',
            '033230,Services,N/A,Laundry,Uncategorized,"Rp60.000,00",N/A,N/A',
            '310725,Product,SP-01,Shaka Poncho,Merchandise Item,"Rp600.000,00",-2,0',
            ',Product,,,Merchandise Item,"Rp50.000,00",,',
        ];
    }

    private function existing(): void
    {
        CatalogItem::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'PONCHO', 'name' => 'Old poncho', 'category' => 'other', 'price_minor' => 500_000, 'sku' => 'SP-01',
        ]);
        CatalogItem::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'AIRPORT', 'name' => 'airport pick up', 'category' => 'transport', 'price_minor' => 500_000,
        ]);
    }

    public function test_an_item_keeps_its_group_and_sku(): void
    {
        $this->withoutVite();
        $this->as('manager')->post('/items', [
            'code' => 'PRIV', 'name' => 'Private surf session', 'category' => 'activity', 'price_minor' => 1_000_000,
            'group_name' => ' Surf Session ', 'sku' => ' pr-001 ',
        ])->assertSessionHasNoErrors();

        $item = CatalogItem::withoutGlobalScopes()->where('code', 'PRIV')->firstOrFail();
        $this->assertSame('Surf Session', $item->group_name);
        $this->assertSame('PR-001', $item->sku);

        $this->as('manager')->post('/items', [
            'code' => 'PRIV2', 'name' => 'Another', 'category' => 'activity', 'price_minor' => 1_000, 'sku' => 'PR-001',
        ])->assertSessionHasErrors('sku');

        $this->as('manager')->post("/items/{$item->id}", [
            'name' => 'Private surf session', 'category' => 'activity', 'price_minor' => 1_000_000, 'group_name' => 'Surf lessons', 'sku' => 'PR-001',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Surf lessons', $item->fresh()->group_name);

        $this->as('manager')->get('/items')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('items.0.group_name', 'Surf lessons')
                ->where('items.0.sku', 'PR-001')
                ->where('groups', ['Surf lessons']));
    }

    public function test_the_preview_says_what_each_row_will_do_and_writes_nothing(): void
    {
        $this->withoutVite();
        $this->existing();

        $this->as('manager')->post('/items/import/preview', ['file' => $this->csv($this->cloudbedsLines())])->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Items/Import')
                ->where('preview.counts', ['import' => 4, 'skip' => 2, 'error' => 2])
                ->where('preview.groups', [
                    ['name' => 'Laundry', 'category' => 'laundry'],
                    ['name' => 'Surf Session', 'category' => 'activity'],
                    ['name' => 'Uncategorized', 'category' => 'other'],
                ])
                ->where('preview.rows.0.action', 'skip')
                ->where('preview.rows.0.reason', 'name_exists')
                ->where('preview.rows.1.action', 'import')
                ->where('preview.rows.1.price_minor', 800_000)
                ->where('preview.rows.2.code', 'PR-001')
                ->where('preview.rows.3.action', 'error')
                ->where('preview.rows.3.reason', 'no_price')
                ->where('preview.rows.5.action', 'import')
                ->where('preview.rows.6.reason', 'sku_exists')
                ->where('preview.rows.7.reason', 'no_name'));

        $this->assertSame(2, CatalogItem::withoutGlobalScopes()->count());
    }

    public function test_the_import_creates_items_with_the_tax_category_chosen_per_group(): void
    {
        $this->existing();

        $this->as('manager')->post('/items/import', [
            'file' => $this->csv($this->cloudbedsLines()),
            'group_categories' => ['Surf Session' => 'activity', 'Laundry' => 'laundry', 'Uncategorized' => 'laundry'],
        ])->assertRedirect('/items')->assertSessionHas('success');

        $this->assertSame(6, CatalogItem::withoutGlobalScopes()->count());
        $items = CatalogItem::withoutGlobalScopes()->orderBy('id')->get()->keyBy('name');
        $this->assertSame('activity', $items['Private Surf Session']->category);
        $this->assertSame('Surf Session', $items['Private Surf Session']->group_name);
        $this->assertSame('PR-001', $items['Private Surf Session']->sku);
        $this->assertSame('PR-001', $items['Private Surf Session']->code);
        $this->assertSame(1_000_000, $items['Private Surf Session']->price_minor);
        $this->assertTrue($items['Private Surf Session']->apply_taxes);
        $this->assertSame('ADDITIONAL-SURF-SCHOOL', $items['Additional Surf School']->code);
        $this->assertNull($items['Additional Surf School']->sku);
        $this->assertSame('laundry', $items['Laundry']->category);
        $this->assertSame(2, CatalogItem::withoutGlobalScopes()->where('name', 'Laundry')->count());
        $this->assertSame(['LAUNDRY', 'LAUNDRY-2'], CatalogItem::withoutGlobalScopes()->where('name', 'Laundry')->orderBy('id')->pluck('code')->all());
        $this->assertSame('Old poncho', CatalogItem::withoutGlobalScopes()->where('sku', 'SP-01')->value('name'));

        $audit = AuditLog::withoutGlobalScopes()->where('action', 'property.catalog_imported')->firstOrFail();
        $this->assertSame(4, $audit->metadata['imported']);
    }

    public function test_only_rate_managers_import_and_bad_files_are_refused(): void
    {
        $this->as('front_desk')->post('/items/import/preview', ['file' => $this->csv($this->cloudbedsLines())])->assertForbidden();
        $this->as('front_desk')->post('/items/import', ['file' => $this->csv($this->cloudbedsLines())])->assertForbidden();

        $this->as('manager')->post('/items/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('items.csv', "Foo,Bar\n1,2\n"),
        ])->assertSessionHasErrors('file');
        $this->as('manager')->post('/items/import', [
            'file' => UploadedFile::fake()->create('items.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors('file');
        $this->as('manager')->post('/items/import', [
            'file' => $this->csv($this->cloudbedsLines()), 'group_categories' => ['Surf Session' => 'casino'],
        ])->assertSessionHasErrors('group_categories.Surf Session');

        $this->assertSame(0, CatalogItem::withoutGlobalScopes()->count());
    }
}

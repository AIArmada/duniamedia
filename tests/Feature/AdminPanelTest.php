<?php

namespace Tests\Feature;

use AIArmada\Products\Models\Product;
use App\Features\Creators\Models\CreatorProfile;
use App\Features\Identity\Api\ListsParties;
use App\Features\Identity\Models\Party;
use App\Features\Identity\Models\User;
use App\Features\Sales\Models\Quote;
use Database\Seeders\MediaCatalogueSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminPanelTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_resources_render(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'password',
        ]);

        $admin->assignRole('super_admin');

        $this->actingAs($admin);

        foreach ([
            '/admin',
            '/admin/products',
            '/admin/products/create',
            '/admin/bookings',
            '/admin/bookings/create',
            '/admin/orders',
            '/admin/orders/create',
            '/admin/price-lists',
            '/admin/inventory-locations',
            '/admin/inventory-levels',
            '/admin/tax-rates',
            '/admin/promotions',
            '/admin/vouchers',
            '/admin/media-properties',
            '/admin/creator-profiles',
            '/admin/enquiries',
            '/admin/advisor-sessions',
            '/admin/campaigns',
            '/admin/quotes',
            '/admin/quote-lines',
            '/admin/services',
            '/admin/projects',
        ] as $path) {
            $this->get($path)->assertOk();
        }

        $this->seed(MediaCatalogueSeeder::class);
        $product = Product::query()->where('slug', '988-fm-2026-radio-digital')->firstOrFail();

        $this->get('/admin/products/'.$product->getRouteKey().'/edit')->assertOk();
    }

    public function test_admin_party_labels_are_batched_for_populated_tables(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'password',
        ]);
        $admin->assignRole('super_admin');
        $this->actingAs($admin);

        $first = Party::factory()->create(['display_name' => 'Alpha Media Party']);
        $second = Party::factory()->create(['display_name' => 'Beta Media Party']);

        foreach ([$first, $second] as $party) {
            CreatorProfile::factory()->create(['creator_party_id' => $party->id]);
            Quote::factory()->create(['buyer_party_id' => $party->id]);
        }

        foreach (['/admin/creator-profiles', '/admin/quotes'] as $path) {
            DB::flushQueryLog();
            DB::enableQueryLog();

            try {
                $this->get($path)->assertOk()->assertSee('Alpha Media Party')->assertSee('Beta Media Party');
                $queries = array_filter(DB::getQueryLog(), fn (array $query): bool => preg_match('/^select\\s+["`]?display_name["`]?(?:\\s*,\\s*["`]?id["`]?)?\\s+from\\s+["`]?parties\\b/i', $query['query']) === 1);
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }

            $this->assertCount(1, $queries, $path);
        }
    }

    public function test_party_form_search_is_bounded_and_resolves_selected_values_independently(): void
    {
        for ($i = 0; $i < 55; $i++) {
            Party::factory()->create(['display_name' => sprintf('Directory Match %02d', $i)]);
        }

        $selected = Party::factory()->create(['display_name' => 'Directory Match Z']);
        $unrelated = Party::factory()->create(['display_name' => 'Unrelated Party']);
        $parties = app(ListsParties::class);

        $results = $parties->searchOptions('directory match');

        $this->assertCount(50, $results);
        $this->assertSame('Directory Match 00', reset($results));
        $this->assertSame('Directory Match 49', end($results));
        $this->assertArrayNotHasKey($selected->id, $results);
        $this->assertArrayNotHasKey($unrelated->id, $results);
        $this->assertSame([$selected->id => 'Directory Match Z'], $parties->searchOptions('Match Z'));
        $this->assertSame('Directory Match Z', $parties->optionLabel($selected->id));
        $this->assertNull($parties->optionLabel((string) Str::uuid()));
        $this->assertNull($parties->optionLabel('invalid-uuid'));
    }

    public function test_editor_permissions_limit_the_resources_they_can_see(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $editor = User::create([
            'name' => 'Editor',
            'email' => 'editor@example.com',
            'password' => 'password',
        ]);

        $editor->assignRole('editor');

        $this->actingAs($editor);

        $this->get('/admin/products')->assertForbidden();
        $this->get('/admin/enquiries')->assertForbidden();
    }
}

<?php

namespace Tests\Feature;

use AIArmada\Products\Models\Product;
use App\Features\Clients\Api\ListsCampaigns;
use App\Features\Clients\Models\Campaign;
use App\Features\Clients\Models\Project;
use App\Features\Creators\Api\ListsCreators;
use App\Features\Creators\Models\CreatorProfile;
use App\Features\Identity\Api\ListsParties;
use App\Features\Identity\Models\Party;
use App\Features\Identity\Models\User;
use App\Features\Inventory\Api\ListsInventoryWindows;
use App\Features\Inventory\Models\InventoryPool;
use App\Features\Inventory\Models\InventoryWindow;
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
            Campaign::query()->create([
                'client_party_id' => $party->id,
                'advertiser_party_id' => $party->id,
                'name' => 'Campaign '.$party->id,
                'campaign_code' => $party->id,
                'slug' => $party->id,
            ]);
            Project::query()->create([
                'client_party_id' => $party->id,
                'project_name' => 'Project '.$party->id,
                'project_code' => $party->id,
                'slug' => $party->id,
            ]);
        }

        foreach (['/admin/creator-profiles', '/admin/quotes', '/admin/campaigns', '/admin/projects'] as $path) {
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

        foreach (['/admin/creator-profiles', '/admin/campaigns', '/admin/projects'] as $path) {
            $this->get($path.'?search=alpha%20media%20party')->assertOk()->assertSee('Alpha Media Party')->assertDontSee('Beta Media Party');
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

    public function test_catalogue_selectors_resolve_search_results_and_reject_invalid_ids(): void
    {
        $party = Party::factory()->create(['display_name' => 'Selector Creator']);
        $creator = CreatorProfile::factory()->create(['creator_party_id' => $party->id]);
        $hiddenParty = Party::factory()->create(['display_name' => 'Selector Creator Paused']);
        $hidden = CreatorProfile::factory()->create(['creator_party_id' => $hiddenParty->id, 'status' => 'paused']);
        $campaign = Campaign::query()->create([
            'client_party_id' => $party->id,
            'advertiser_party_id' => $party->id,
            'name' => 'Selector Campaign',
            'campaign_code' => 'selector-campaign',
            'slug' => 'selector-campaign',
        ]);
        $pool = InventoryPool::query()->create([
            'placement_id' => (string) Str::uuid(),
            'unit_code' => 'spot',
            'capacity_model' => 'quantity',
        ]);
        $window = InventoryWindow::query()->create([
            'pool_id' => $pool->id,
            'starts_at' => '2026-12-01 00:00:00',
            'ends_at' => '2026-12-31 00:00:00',
            'capacity' => 10,
        ]);

        $creators = app(ListsCreators::class);
        $campaigns = app(ListsCampaigns::class);
        $windows = app(ListsInventoryWindows::class);

        $this->assertSame([$creator->id => 'Selector Creator'], $creators->searchOptions('selector creator'));
        $this->assertSame('Selector Creator', $creators->optionLabel($creator->id));
        $this->assertNull($creators->optionLabel($hidden->id));
        $this->assertSame([$campaign->id => 'Selector Campaign'], $campaigns->searchOptions('selector campaign'));
        $this->assertSame('Selector Campaign', $campaigns->optionLabel($campaign->id));
        $this->assertSame([$window->id => '2026-12-01 -> 2026-12-31'], $windows->searchOptions('2026-12'));
        $this->assertSame('2026-12-01 -> 2026-12-31', $windows->optionLabel($window->id));

        foreach ([$creators, $campaigns, $windows] as $selector) {
            $this->assertSame([], $selector->searchOptions('no-matching-record'));
            $this->assertNull($selector->optionLabel('invalid-uuid'));
            $this->assertNull($selector->optionLabel((string) Str::uuid()));
        }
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

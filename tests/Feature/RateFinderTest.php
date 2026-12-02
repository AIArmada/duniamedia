<?php

namespace Tests\Feature;

use App\Features\Catalog\EntryPoints\Livewire\RateFinder;
use App\Features\Catalog\Models\RateCardEntry;
use App\Features\Catalog\Models\MediaProperty;
use App\Features\Catalog\Models\RateCardSection;
use Database\Seeders\MediaCatalogueSeeder;
use Database\Seeders\RateCardContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class RateFinderTest extends TestCase
{
    use RefreshDatabase;

    public function test_rate_finder_renders_seeded_rate_lines(): void
    {
        $this->seed(MediaCatalogueSeeder::class);
        $this->seed(RateCardContentSeeder::class);

        $this->assertGreaterThan(0, RateCardEntry::query()->whereHas('rateSection.channels')->count());

        $this->get('/rates')
            ->assertOk()
            ->assertSee('Media Rate Exchange')
            ->assertSee('Add to plan');
    }

    public function test_rates_can_be_compared_across_searches_and_removed(): void
    {
        $this->seed(MediaCatalogueSeeder::class);
        $this->seed(RateCardContentSeeder::class);

        $entries = RateCardEntry::query()->publiclyListed()
            ->where('price_rm', '>', 0)->limit(5)->get();
        $this->assertCount(5, $entries);

        $component = Livewire::test(RateFinder::class)
            ->call('toggleComparison', $entries[0]->id)
            ->set('search', 'no-rate-matches-this-keyword')
            ->assertSee('No rates match those filters.')
            ->call('toggleComparison', $entries[1]->id)
            ->set('showComparison', true)
            ->assertSee('Compare placements')
            ->assertSee($entries[0]->item)
            ->assertSee($entries[1]->item)
            ->call('toggleComparison', $entries[2]->id)
            ->call('toggleComparison', $entries[3]->id)
            ->call('toggleComparison', $entries[4]->id)
            ->assertHasErrors('comparison')
            ->assertSet('comparison', $entries->take(4)->pluck('id')->all());

        $component->call('clearFilters')
            ->assertSet('comparison', $entries->take(4)->pluck('id')->all())
            ->call('toggleComparison', $entries[0]->id)
            ->assertSet('comparison', $entries->slice(1, 3)->pluck('id')->values()->all())
            ->call('clearComparison')
            ->assertSet('comparison', [])
            ->assertSet('showComparison', false);
    }

    public function test_rate_search_is_case_insensitive_and_excludes_private_channels(): void
    {
        $this->seed(MediaCatalogueSeeder::class);
        $this->seed(RateCardContentSeeder::class);

        $entry = RateCardEntry::query()->publiclyListed()->firstOrFail();
        $entry->update(['item' => 'Unique Mixed Case Rate']);
        $section = RateCardSection::query()->findOrFail($entry->section_id);
        $private = MediaProperty::query()->create([
            'name' => 'Private rate channel',
            'slug' => 'private-rate-channel',
            'property_type' => 'channel',
            'is_public' => false,
        ]);

        $this->get('/rates?q=unique+mixed+case+rate')
            ->assertOk()
            ->assertSee('Unique Mixed Case Rate');

        $section->channels()->sync([$private->id]);

        $this->get('/rates?q=unique+mixed+case+rate')
            ->assertOk()
            ->assertDontSee('Unique Mixed Case Rate');

        Livewire::test(RateFinder::class)
            ->call('toggleComparison', $entry->id)
            ->assertStatus(404);
    }

    public function test_rate_filters_use_catalogue_units_packages_and_budget(): void
    {
        $this->seed(MediaCatalogueSeeder::class);
        $this->seed(RateCardContentSeeder::class);

        $entry = RateCardEntry::query()
            ->publiclyListed()
            ->whereNotNull('unit')
            ->where('is_package', true)
            ->where('price_rm', '>', 0)
            ->firstOrFail();

        Livewire::test(RateFinder::class)
            ->set('search', $entry->item)
            ->set('unit', $entry->unit)
            ->set('package', 'package')
            ->set('minPrice', (string) $entry->price_rm)
            ->set('maxPrice', (string) $entry->price_rm)
            ->assertSee($entry->item)
            ->set('owner', 'nonexistent-media-owner')
            ->assertSee('No rates match those filters.')
            ->call('clearFilters')
            ->assertSet('unit', 'all')
            ->assertSet('package', 'all')
            ->assertSet('minPrice', '')
            ->assertSet('maxPrice', '');
    }
}

<?php

namespace Tests\Feature;

use App\Features\Catalog\Api\PresentsRateLines;
use App\Features\Catalog\EntryPoints\Livewire\RateFinder;
use App\Features\Catalog\Models\MediaProfile;
use App\Features\Catalog\Models\MediaProperty;
use App\Features\Catalog\Models\RateCardEntry;
use App\Features\Catalog\Models\RateCardSection;
use App\Features\Catalog\Persistence\WriteRateCardEntries;
use App\Features\Catalog\Support\RateCardPresenter;
use Database\Seeders\MediaCatalogueSeeder;
use Database\Seeders\RateCardContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesMediaOffers;
use Tests\TestCase;

class RateFinderTest extends TestCase
{
    use CreatesMediaOffers;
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

    public function test_rate_replacement_rejects_foreign_references_and_public_reads_exclude_mismatched_sections(): void
    {
        $product = $this->createMediaOffer();
        $other = $this->createMediaOffer();
        $profile = MediaProfile::query()->where('product_id', $other->id)->firstOrFail();
        $section = RateCardSection::query()->create([
            'product_id' => $other->id,
            'key' => 'foreign-section',
            'title' => 'Foreign section',
        ]);
        $channel = MediaProperty::query()->create([
            'name' => 'Foreign channel',
            'slug' => 'foreign-rate-channel',
            'property_type' => 'channel',
            'is_public' => true,
        ]);
        $section->channels()->attach($channel->id);

        $existing = RateCardEntry::query()->create([
            'product_id' => $product->id,
            'source_file' => 'test.pdf',
            'page' => 1,
            'item' => 'Existing rate',
            'price_rm' => 100,
        ]);

        foreach ([['section_id' => $section->id], ['media_profile_id' => $profile->id], ['section_id' => 'invalid']] as $reference) {
            try {
                app(WriteRateCardEntries::class)->replaceForProduct($product, [['product_id' => $product->id] + $reference]);
                $this->fail('Invalid references must be rejected before replacement.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('Rate-card', $exception->getMessage());
            }

            $this->assertDatabaseHas('rate_card_entries', ['id' => $existing->id]);
        }

        $existing->update(['section_id' => $section->id]);

        $this->assertFalse(RateCardEntry::query()->publiclyListed()->whereKey($existing->id)->exists());
        $this->assertNull(app(PresentsRateLines::class)->find($existing->id));
        $this->assertSame([], app(PresentsRateLines::class)->search('Existing rate', 0));

        $valid = RateCardEntry::query()->create([
            'product_id' => $other->id,
            'section_id' => $section->id,
            'source_file' => 'test.pdf',
            'page' => 1,
            'item' => 'Valid rate',
            'price_rm' => 50,
        ]);

        foreach ([RateCardPresenter::forProduct($other->id), RateCardPresenter::forChannel($channel)] as $presented) {
            $this->assertCount(1, $presented);
            $this->assertSame([$valid->id], array_column($presented[0]['entries'], 'id'));
        }
    }

    public function test_rate_facets_only_include_publicly_listed_rate_inventory(): void
    {
        $product = $this->createMediaOffer([], ['location_label' => 'Public rate location']);
        $this->createMediaOffer([], ['location_label' => 'Unlisted rate location']);
        $this->createMediaOffer(['status' => 'draft'], ['location_label' => 'Draft rate location']);

        $channel = MediaProperty::query()->create([
            'name' => 'Public rate channel',
            'slug' => 'public-rate-channel',
            'property_type' => 'channel',
            'medium' => 'Outdoor',
            'is_public' => true,
        ]);
        $empty = MediaProperty::query()->create([
            'name' => 'Empty rate channel',
            'slug' => 'empty-rate-channel',
            'property_type' => 'channel',
            'medium' => 'Radio',
            'is_public' => true,
        ]);
        $section = RateCardSection::query()->create([
            'product_id' => $product->id,
            'key' => 'facet-test',
            'title' => 'Facet test',
        ]);
        $section->channels()->attach($channel->id);
        RateCardEntry::query()->create([
            'product_id' => $product->id,
            'section_id' => $section->id,
            'source_file' => 'test.pdf',
            'page' => 1,
            'item' => 'Facet test rate',
            'price_rm' => 100,
        ]);

        Livewire::test(RateFinder::class)
            ->assertViewHas('locations', fn ($locations): bool => $locations->all() === ['Public rate location'])
            ->assertViewHas('channels', fn ($channels): bool => $channels->modelKeys() === [$channel->id])
            ->assertViewHas('mediums', fn ($mediums): bool => $mediums->all() === ['Outdoor']);

        $channel->update(['is_public' => false]);

        Livewire::test(RateFinder::class)
            ->assertViewHas('locations', fn ($locations): bool => $locations->isEmpty())
            ->assertViewHas('channels', fn ($channels): bool => ! $channels->contains('id', $empty->id) && $channels->isEmpty());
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

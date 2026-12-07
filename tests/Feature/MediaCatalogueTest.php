<?php

namespace Tests\Feature;

use AIArmada\Pricing\Models\PriceList;
use AIArmada\Products\Enums\ProductStatus;
use AIArmada\Products\Enums\ProductVisibility;
use AIArmada\Products\Models\Product;
use App\Features\Catalog\Actions\DeleteMediaOffer;
use App\Features\Catalog\Actions\SaveMediaProfile;
use App\Features\Catalog\Api\PresentsMedia;
use App\Features\Catalog\Api\ResolvesMediaProfiles;
use App\Features\Catalog\Models\MediaProfile;
use App\Features\Catalog\Models\RateCardAsset;
use App\Features\Catalog\Models\RateCardNote;
use App\Features\Catalog\Models\RateCardSection;
use App\Features\Catalog\Models\MediaProperty;
use App\Features\Catalog\Persistence\WriteDeckChannels;
use App\Features\Catalog\Persistence\WriteMediaProfiles;
use App\Features\Catalog\Persistence\WriteRateCardBlocks;
use App\Features\Catalog\Persistence\WriteRateCardSections;
use App\Features\Catalog\Support\MediaDirectory;
use App\Features\Catalog\Support\RateCardPresenter;
use App\Features\Identity\Api\ResolvesParties;
use App\Features\Creators\Models\CreatorProfile;
use App\Features\Identity\Models\Party;
use App\Features\Inventory\Models\InventoryPool;
use App\Features\Inventory\Models\InventoryWindow;
use Database\Seeders\MediaCatalogueSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesMediaOffers;
use Tests\TestCase;

class MediaCatalogueTest extends TestCase
{
    use CreatesMediaOffers;
    use RefreshDatabase;

    public function test_catalogue_is_seeded_as_products_with_media_profiles(): void
    {
        foreach (range(1, 4) as $number) {
            $party = Party::query()->create([
                'party_type' => 'individual',
                'display_name' => 'Demo Creator '.$number,
                'slug' => 'demo-creator-'.$number,
                'status' => 'active',
            ]);

            CreatorProfile::query()->create([
                'creator_party_id' => $party->id,
                'creator_type' => 'creator',
                'slug' => 'demo-creator-'.$number,
                'verification_status' => 'verified',
                'status' => 'active',
            ]);
        }

        $this->seed(MediaCatalogueSeeder::class);

        $this->assertSame(53, Product::query()->count());
        $this->assertSame(53, MediaProfile::query()->count());
        $this->assertSame(4, MediaProfile::query()->whereNotNull('creator_profile_id')->count());
        $this->assertSame(32, MediaProfile::query()->where('pricing_mode', 'indicative')->count());
        $this->assertSame(21, MediaProfile::query()->where('pricing_mode', 'on_request')->count());
        $this->assertSame(1, PriceList::query()->where('slug', 'duniamedia-myr-2026')->count());

        $product = Product::query()->where('slug', '988-fm-2026-radio-digital')->firstOrFail();

        $this->assertSame(ProductStatus::Active, $product->status);
        $this->assertSame(ProductVisibility::CatalogSearch, $product->visibility);
        $this->assertSame(0, $product->price);
        $this->assertSame('30s spot', $product->mediaProfile->unit_code);
        $this->assertSame('100.00', $product->mediaProfile->price_from);

        $priceList = PriceList::query()->where('slug', 'duniamedia-myr-2026')->sole();
        $profileId = $product->mediaProfile->getKey();

        $this->seed(MediaCatalogueSeeder::class);

        $this->assertSame(53, Product::query()->count());
        $this->assertSame(53, MediaProfile::query()->count());
        $this->assertSame($product->getKey(), Product::query()->where('slug', $product->slug)->sole()->getKey());
        $this->assertSame($profileId, $product->refresh()->mediaProfile->getKey());
        $this->assertSame($priceList->getKey(), PriceList::query()->where('slug', 'duniamedia-myr-2026')->sole()->getKey());
        $this->assertArrayNotHasKey('legacy_offering_slug', $product->metadata ?? []);
    }

    public function test_media_offer_deletion_removes_only_its_owned_catalogue_details(): void
    {
        $product = $this->createMediaOffer();
        $other = $this->createMediaOffer();
        $property = MediaProperty::query()->create([
            'name' => 'Shared channel',
            'slug' => 'shared-channel',
            'property_type' => 'channel',
            'is_public' => true,
        ]);

        foreach ([$product, $other] as $offer) {
            $profile = MediaProfile::query()->where('product_id', $offer->id)->firstOrFail();
            $profile->channels()->attach($property->id);
            $section = RateCardSection::query()->create([
                'product_id' => $offer->id,
                'key' => 'rates',
                'title' => 'Rates',
            ]);
            $section->channels()->attach($property->id);
            RateCardNote::query()->create(['product_id' => $offer->id, 'note' => 'Note']);
            RateCardAsset::query()->create(['product_id' => $offer->id, 'path' => 'asset.webp', 'alt' => 'Asset']);
            app(WriteRateCardBlocks::class)->replaceFor($offer, [['type' => 'text', 'payload' => []]]);
        }

        $this->assertTrue(app(DeleteMediaOffer::class)->handle($product));

        $this->assertDatabaseMissing($product->getTable(), ['id' => $product->id]);
        $this->assertDatabaseHas($other->getTable(), ['id' => $other->id]);
        foreach (['media_profiles', 'rate_card_sections', 'rate_card_notes', 'rate_card_assets'] as $table) {
            $this->assertDatabaseMissing($table, ['product_id' => $product->id]);
            $this->assertDatabaseHas($table, ['product_id' => $other->id]);
        }
        $this->assertDatabaseMissing('rate_card_blocks', ['blockable_id' => $product->id]);
        $this->assertDatabaseHas('rate_card_blocks', ['blockable_id' => $other->id]);
        $this->assertDatabaseCount('media_profile_media_property', 1);
        $this->assertDatabaseCount('rate_card_section_media_property', 1);
        $this->assertDatabaseHas('media_properties', ['id' => $property->id]);
    }

    public function test_media_profile_writes_validate_inventory_placement_assignments(): void
    {
        $product = $this->createMediaOffer();
        $placementId = (string) \Illuminate\Support\Str::uuid7();
        $otherPlacementId = (string) \Illuminate\Support\Str::uuid7();
        $pool = InventoryPool::query()->create([
            'placement_id' => $placementId,
            'unit_code' => 'spot',
            'capacity_model' => 'quantity',
        ]);
        $window = InventoryWindow::query()->create([
            'pool_id' => $pool->id,
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
            'capacity' => 3,
        ]);

        $profile = app(SaveMediaProfile::class)->handle($product->id, [
            'placement_id' => $placementId,
            'inventory_window_id' => $window->id,
        ]);

        foreach ([
            fn () => app(SaveMediaProfile::class)->handle($product->id, ['placement_id' => $otherPlacementId]),
            fn () => app(WriteMediaProfiles::class)->update($profile, ['placement_id' => null]),
            fn () => app(WriteMediaProfiles::class)->upsert(['product_id' => $product->id], ['inventory_window_id' => 'invalid']),
        ] as $mutation) {
            try {
                $mutation();
                $this->fail('Invalid inventory assignments must not be persisted.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertSame('A media profile inventory window must belong to its placement.', $exception->getMessage());
            }

            $this->assertDatabaseHas('media_profiles', [
                'product_id' => $product->id,
                'placement_id' => $placementId,
                'inventory_window_id' => $window->id,
            ]);
        }

        app(WriteMediaProfiles::class)->update($profile, ['placement_id' => $otherPlacementId, 'inventory_window_id' => null]);
        $this->assertDatabaseHas('media_profiles', [
            'product_id' => $product->id,
            'placement_id' => $otherPlacementId,
            'inventory_window_id' => null,
        ]);
    }

    public function test_public_deck_metadata_excludes_private_channels_and_their_assets(): void
    {
        $product = $this->createMediaOffer();
        $profile = MediaProfile::query()->where('product_id', $product->id)->firstOrFail();
        $public = MediaProperty::query()->create([
            'name' => 'Public channel',
            'slug' => 'public-channel',
            'property_type' => 'channel',
            'is_public' => true,
        ]);
        $private = MediaProperty::query()->create([
            'name' => 'Private channel',
            'slug' => 'private-channel',
            'property_type' => 'channel',
            'is_public' => false,
        ]);
        $profile->channels()->attach([$public->id, $private->id]);

        foreach (['general' => null, 'public' => $public->id, 'private' => $private->id] as $name => $propertyId) {
            RateCardAsset::query()->create([
                'product_id' => $product->id,
                'media_property_id' => $propertyId,
                'path' => $name.'.webp',
                'alt' => $name,
                'kind' => 'official',
            ]);
        }

        $catalogue = app(PresentsMedia::class);
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $channels = $catalogue->channels($product->id);
            $channelQueries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertSame(['public-channel'], array_column($channels, 'slug'));
        $this->assertCount(1, $channelQueries);
        $this->assertEqualsCanonicalizing(['general.webp', 'public.webp'], array_column($catalogue->assets($product->id), 'path'));

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $this->get(route('media.channel.show', $public->slug))
                ->assertOk()
                ->assertViewHas('visualAssets', fn (array $assets): bool => count($assets) === 2
                    && in_array('general.webp', array_column($assets, 'path'), true)
                    && in_array('public.webp', array_column($assets, 'path'), true));

            $propertyQueries = array_filter(DB::getQueryLog(), fn (array $query): bool => preg_match('/^select\\s+\\*\\s+from\\s+["`]?media_properties["`]?\\s+where\\s/i', $query['query']) === 1
                && (in_array($public->slug, $query['bindings'], true) || in_array($public->id, $query['bindings'], true)));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertCount(1, $propertyQueries);
        $this->get(route('media.channel.show', $private->slug))->assertNotFound();
        $this->assertSame([], RateCardPresenter::forChannel($private));

        foreach (['general' => null, 'public' => $public->id, 'private' => $private->id] as $key => $propertyId) {
            $section = RateCardSection::query()->create(['product_id' => $product->id, 'key' => $key, 'title' => $key]);

            if ($propertyId !== null) {
                $section->channels()->attach($propertyId);
            }
        }

        $this->assertEqualsCanonicalizing(['general', 'public'], array_column(RateCardPresenter::forProduct($product->id), 'key'));

        $product->update(['status' => 'draft']);
        $this->assertSame([], RateCardPresenter::forProduct($product->id));
        $this->assertSame([], $catalogue->channels($product->id));
        $this->assertSame([], $catalogue->assets($product->id));
    }

    public function test_group_rate_cards_load_entries_only_for_matching_sections(): void
    {
        $product = $this->createMediaOffer();
        $profile = MediaProfile::query()->where('product_id', $product->id)->firstOrFail();
        $channel = MediaProperty::query()->create([
            'name' => 'Radio channel',
            'slug' => 'test-radio',
            'property_type' => 'channel',
            'medium' => 'Radio',
            'is_public' => true,
        ]);
        $group = MediaProperty::query()->create([
            'name' => 'Media group',
            'slug' => 'test-group',
            'property_type' => 'channel',
            'medium' => 'Digital',
            'is_public' => true,
        ]);
        $profile->channels()->attach([$channel->id, $group->id]);
        $radio = RateCardSection::query()->create(['product_id' => $product->id, 'key' => 'radio-spots', 'title' => 'Radio spots']);
        $digital = RateCardSection::query()->create(['product_id' => $product->id, 'key' => 'website', 'title' => 'Website banners']);
        $radio->channels()->attach($group->id);
        $digital->channels()->attach($group->id);

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $sections = RateCardPresenter::forChannel($channel);
            $entryQueries = array_values(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'rate_card_entries')));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertSame(['radio-spots'], array_column($sections, 'key'));
        $this->assertTrue($sections[0]['is_group_fallback']);
        $this->assertCount(1, $entryQueries);
        $this->assertContains($radio->id, $entryQueries[0]['bindings']);
        $this->assertNotContains($digital->id, $entryQueries[0]['bindings']);
    }

    public function test_deck_editorial_blocks_use_the_canonical_product_owner(): void
    {
        $product = $this->createMediaOffer();
        $other = $this->createMediaOffer();
        $writer = app(WriteRateCardBlocks::class);
        $writer->replaceFor($product, [
            ['type' => 'text', 'payload' => ['text' => 'Second'], 'sort_order' => 2],
            ['type' => 'text', 'payload' => ['text' => 'First'], 'sort_order' => 1],
        ]);
        $writer->replaceFor($other, [['type' => 'text', 'payload' => ['text' => 'Unrelated']]]);

        $catalogue = app(PresentsMedia::class);
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $blocks = $catalogue->contentBlocks($product->id);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertSame([
            ['type' => 'text', 'payload' => ['text' => 'First']],
            ['type' => 'text', 'payload' => ['text' => 'Second']],
        ], $blocks);
        $this->assertCount(1, $queries);

        $product->update(['status' => 'draft']);
        $this->assertSame([], $catalogue->contentBlocks($product->id));
    }

    public function test_editorial_block_replacement_batches_inserts(): void
    {
        $product = $this->createMediaOffer();
        $writer = app(WriteRateCardBlocks::class);
        $writer->replaceFor($product, [['type' => 'text', 'payload' => ['text' => 'Old']]]);
        $rows = array_map(fn (int $index): array => ['type' => 'text', 'payload' => ['text' => (string) $index]], range(1, 25));

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $this->assertSame(25, $writer->replaceFor($product, $rows));
            $inserts = array_filter(DB::getQueryLog(), fn (array $query): bool => str_starts_with(strtolower($query['query']), 'insert into') && str_contains($query['query'], 'rate_card_blocks'));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertCount(1, $inserts);
        $this->assertSame($rows, app(PresentsMedia::class)->contentBlocks($product->id));
    }

    public function test_section_replacement_batches_channel_links_and_clears_empty_decks(): void
    {
        $product = $this->createMediaOffer();
        $channel = MediaProperty::query()->create([
            'name' => 'Batch channel',
            'slug' => 'section-batch-channel',
            'property_type' => 'channel',
        ]);
        $writer = app(WriteRateCardSections::class);
        $rows = array_map(fn (int $index): array => [
            'key' => 'section-'.$index,
            'title' => 'Section '.$index,
            'channel_ids' => [$channel->id],
        ], range(1, 25));

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $sections = $writer->replaceForProduct($product, $rows);
            $sectionInserts = array_filter(DB::getQueryLog(), fn (array $query): bool => preg_match('/^insert into ["`]?rate_card_sections["`]?\s/i', $query['query']) === 1);
            $inserts = array_filter(DB::getQueryLog(), fn (array $query): bool => str_starts_with(strtolower($query['query']), 'insert into') && str_contains($query['query'], 'rate_card_section_media_property'));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertCount(25, $sections);
        $this->assertSame(array_column($rows, 'key'), array_keys($sections));
        $this->assertCount(1, $sectionInserts);
        $this->assertCount(1, $inserts);
        $this->assertSame(25, DB::table('rate_card_section_media_property')->where('media_property_id', $channel->id)->count());

        $this->assertSame([], $writer->replaceForProduct($product, []));
        $this->assertSame(0, RateCardSection::query()->where('product_id', $product->id)->count());
        $this->assertSame(0, DB::table('rate_card_section_media_property')->where('media_property_id', $channel->id)->count());
    }

    public function test_deck_channel_replacement_deduplicates_channels_and_clears_links(): void
    {
        $product = $this->createMediaOffer();
        $profile = MediaProfile::query()->where('product_id', $product->id)->firstOrFail();
        $channel = MediaProperty::query()->create([
            'name' => 'Duplicate channel',
            'slug' => 'duplicate-deck-channel',
            'property_type' => 'channel',
        ]);
        $writer = app(WriteDeckChannels::class);

        $writer->replace($profile, [$channel->id, $channel->id]);
        $this->assertSame([$channel->id], $profile->channels()->get()->modelKeys());

        $writer->replace($profile, []);
        $this->assertSame([], $profile->channels()->get()->modelKeys());
    }

    public function test_party_reads_validate_and_deduplicate_identifiers(): void
    {
        $party = Party::factory()->create();
        $parties = app(ResolvesParties::class);

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $this->assertSame([], $parties->summariesByIds('invalid'));
            $this->assertSame([], $parties->displayNamesByIds('invalid'));
            $this->assertNull($parties->displayName('invalid'));
            $this->assertNull($parties->logoUrl('invalid'));
            $this->assertSame([], DB::getQueryLog());
            $this->assertSame([$party->id => $party->display_name], $parties->displayNamesByIds($party->id, 'invalid', $party->id));
            $this->assertSame([$party->id], DB::getQueryLog()[0]['bindings']);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_invalid_deck_metadata_ids_do_not_query_the_database(): void
    {
        $catalogue = app(PresentsMedia::class);

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $this->assertSame([], $catalogue->channels('invalid'));
            $this->assertSame([], $catalogue->assets('invalid'));
            $this->assertSame([], $catalogue->rateSections('invalid'));
            $this->assertSame([], $catalogue->contentBlocks('invalid'));
            $this->assertSame([], $catalogue->similar('invalid', 5));
            $this->assertSame([], RateCardPresenter::forProduct('invalid'));
            $this->assertSame([], DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_media_profile_deck_relations_use_the_product_id(): void
    {
        $product = $this->createMediaOffer();
        $other = $this->createMediaOffer();
        $profile = MediaProfile::query()->where('product_id', $product->id)->firstOrFail();

        $section = RateCardSection::query()->create(['product_id' => $product->id, 'key' => 'test', 'title' => 'Test section']);
        $asset = RateCardAsset::query()->create(['product_id' => $product->id, 'path' => 'test.webp', 'alt' => 'Test asset']);
        $note = RateCardNote::query()->create(['product_id' => $product->id, 'note' => 'Test note']);

        RateCardSection::query()->create(['product_id' => $other->id, 'key' => 'test', 'title' => 'Unrelated section']);
        RateCardAsset::query()->create(['product_id' => $other->id, 'path' => 'unrelated.webp', 'alt' => 'Unrelated asset']);
        RateCardNote::query()->create(['product_id' => $other->id, 'note' => 'Unrelated note']);

        $this->assertNotSame($profile->id, $product->id);
        $this->assertSame([$section->id], $profile->sections()->get()->modelKeys());
        $this->assertSame([$asset->id], $profile->assets()->get()->modelKeys());
        $this->assertSame([$note->id], $profile->rateCardNotes()->get()->modelKeys());
    }

    public function test_directory_batches_owner_and_deck_lookups(): void
    {
        $owner = Party::factory()->create(['slug' => 'media-prima']);
        $other = Party::factory()->create(['slug' => 'astro']);
        $first = $this->createMediaOffer(['name' => 'First deck'], ['media_owner_party_id' => $owner->id]);
        $second = $this->createMediaOffer(['name' => 'Second deck'], ['media_owner_party_id' => $owner->id]);
        $inactive = $this->createMediaOffer(['status' => 'draft'], ['media_owner_party_id' => $owner->id]);

        $property = MediaProperty::query()->create([
            'name' => 'Batch channel',
            'slug' => 'batch-channel',
            'property_type' => 'channel',
            'owner_party_id' => $owner->id,
        ]);
        $property->decks()->attach(MediaProfile::query()->whereIn('product_id', [$first->id, $second->id, $inactive->id])->pluck('id')->all());

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $ids = app(ResolvesParties::class)->idsBySlugs('media-prima', 'astro', 'missing', 'media-prima');
            $ownerQueries = DB::getQueryLog();
            DB::flushQueryLog();

            $decks = MediaDirectory::rateCardsForProperty($property);
            $this->assertSame(['First deck', 'Second deck'], $decks->map(fn ($deck) => $deck->product->name)->all());
            $decks->each(fn ($deck) => $deck->displayImage());
            $mediaQueries = array_filter(DB::getQueryLog(), fn (array $query): bool => preg_match('/^select\\s+\\*\\s+from\\s+["`]?media["`]?\\s/i', $query['query']) === 1);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertEquals(['media-prima' => $owner->id, 'astro' => $other->id], $ids);
        $this->assertCount(1, $ownerQueries);
        $this->assertCount(1, $mediaQueries);
        $this->assertNotContains($inactive->id, array_values($mediaQueries)[0]['bindings']);
    }

    public function test_booking_profile_details_use_one_query_and_ignore_missing_profiles(): void
    {
        $first = $this->createMediaOffer([], ['placement_id' => null, 'inventory_window_id' => null]);
        $second = $this->createMediaOffer([], ['placement_id' => null, 'inventory_window_id' => null]);
        $missing = Product::factory()->create();

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $resolver = app(ResolvesMediaProfiles::class);
            $this->assertSame([], $resolver->bookingDetailsByProductIds());
            $details = $resolver->bookingDetailsByProductIds($first->id, $second->id, $first->id, $missing->id);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertCount(1, $queries);
        $this->assertCount(2, $details);
        $this->assertSame(['placement_id' => null, 'inventory_window_id' => null], $details[$first->id]);
        $this->assertSame(['placement_id' => null, 'inventory_window_id' => null], $details[$second->id]);
        $this->assertArrayNotHasKey($missing->id, $details);
    }

    public function test_catalogue_search_is_case_insensitive_and_excludes_inactive_products(): void
    {
        $first = $this->createMediaOffer(['name' => 'Mixed Case Billboard']);
        $second = $this->createMediaOffer(['name' => 'Another offer'], ['channel_label' => 'Mixed Case Radio']);
        $this->createMediaOffer(['name' => 'Mixed Case Draft', 'status' => 'draft']);

        $offers = app(PresentsMedia::class)->search('mixed case', 10);

        $this->assertEqualsCanonicalizing([$first->id, $second->id], array_column($offers, 'id'));
    }

    public function test_catalogue_respects_native_product_visibility(): void
    {
        $catalog = $this->createMediaOffer(['name' => 'Visibility catalog', 'visibility' => ProductVisibility::Catalog]);
        $search = $this->createMediaOffer(['name' => 'Visibility search', 'visibility' => ProductVisibility::Search]);
        $individual = $this->createMediaOffer(['name' => 'Visibility individual', 'visibility' => ProductVisibility::Individual]);
        $hidden = $this->createMediaOffer(['name' => 'Visibility hidden', 'visibility' => ProductVisibility::Hidden]);
        $offers = app(PresentsMedia::class);

        $this->assertSame([$catalog->id], array_column($offers->activeOffers(), 'id'));
        $this->assertSame([$search->id], array_column($offers->search('Visibility', 10), 'id'));
        $this->assertNotNull($offers->view($individual->id));
        $this->assertNull($offers->view($hidden->id));
        $this->assertFalse($offers->contains($hidden->id));
        $this->assertSame([], $offers->availableIds($hidden->id));
    }

    public function test_catalogue_batches_seller_lookups_and_preserves_requested_order(): void
    {
        $firstSeller = Party::factory()->create(['display_name' => 'First seller']);
        $secondSeller = Party::factory()->create(['display_name' => 'Second seller']);
        $first = $this->createMediaOffer([], ['media_owner_party_id' => $firstSeller->id]);
        $second = $this->createMediaOffer([], ['media_owner_party_id' => $secondSeller->id]);
        $third = $this->createMediaOffer([], ['media_owner_party_id' => $firstSeller->id]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $offers = app(PresentsMedia::class)->views([$second->id, $first->id, $third->id, $second->id]);
            $partyQueries = array_filter(DB::getQueryLog(), fn (array $query): bool => preg_match('/\\bfrom\\s+["`]?parties\\b/i', $query['query']) === 1);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertSame([$second->id, $first->id, $third->id, $second->id], array_column($offers, 'id'));
        $this->assertSame(['Second seller', 'First seller', 'First seller', 'Second seller'], array_column($offers, 'sellerName'));
        $this->assertSame($offers[0], $offers[3]);
        $this->assertCount(1, $partyQueries);
    }
}

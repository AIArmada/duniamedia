<?php

namespace Tests\Feature;

use App\Features\Advisor\Actions\SubmitAdvisorBrief;
use App\Features\Advisor\EntryPoints\Livewire\MediaAdvisor;
use App\Features\Advisor\Models\AdvisorSession;
use App\Features\Catalog\Api\RegistersMediaAssets;
use App\Features\Catalog\EntryPoints\Livewire\MediaExplorer;
use App\Features\Catalog\Support\MediaDirectory;
use App\Features\Clients\Api\ListsCampaigns;
use App\Features\Clients\Api\ListsClientParties;
use App\Features\Clients\Api\ListsServices;
use App\Features\Clients\EntryPoints\Http\PublicController;
use App\Features\Clients\EntryPoints\Livewire\WorkExplorer;
use App\Features\Clients\Models\Campaign;
use App\Features\Clients\Models\ClientReference;
use App\Features\Clients\Models\Service;
use App\Features\Clients\Support\ClientWork;
use App\Features\Creators\Api\ListsCreators;
use App\Features\Creators\EntryPoints\Livewire\CreatorExplorer;
use App\Features\Creators\EntryPoints\Livewire\CreatorJoin;
use App\Features\Creators\Models\CreatorProfile;
use App\Features\Creators\Persistence\WriteCreatorProfiles;
use App\Features\Identity\Api\ManagesParties;
use App\Features\Identity\Models\Party;
use App\Features\Sales\Api\RecordsEnquiries;
use App\Features\Sales\EntryPoints\Livewire\AssetOwnerForm;
use App\Features\Sales\EntryPoints\Livewire\ContactForm;
use App\Features\Sales\EntryPoints\Livewire\QuoteBuilder;
use Database\Seeders\DrqisCreatorSeeder;
use Database\Seeders\ServiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesMediaOffers;
use Tests\TestCase;

class PublicExperienceTest extends TestCase
{
    use CreatesMediaOffers;
    use RefreshDatabase;

    public function test_client_and_service_directories_select_only_summary_columns(): void
    {
        $party = Party::factory()->create(['display_name' => 'Original Client']);
        ClientReference::query()->create([
            'client_party_id' => $party->id,
            'reference_type' => 'client_logo',
            'permission_granted' => true,
            'public_label' => 'Public Client',
        ]);

        $service = Service::query()->create([
            'service_code' => 'public-service',
            'slug' => 'public-service',
            'name' => 'Public Service',
            'category' => 'Media',
            'summary' => 'Service summary',
            'status' => 'published',
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $clients = app(ListsClientParties::class)->clientParties();
            $services = app(ListsServices::class)->published();
            $reads = array_values(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains(strtolower($query['query']), 'from "client_references"') || str_contains(strtolower($query['query']), 'from "services"')));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertSame($party->id, $clients[0]->id);
        $this->assertSame('Public Client', $clients[0]->displayName);
        $this->assertSame($service->id, $services[0]->id);
        $this->assertSame('Service summary', $services[0]->summary);
        $this->assertCount(2, $reads);
        foreach ($reads as $read) {
            $this->assertStringNotContainsString('select *', strtolower($read['query']));
        }
    }

    public function test_creator_options_resolve_names_in_one_party_query(): void
    {
        $first = Party::factory()->create(['display_name' => 'First Creator']);
        $second = Party::factory()->create(['display_name' => 'Second Creator']);
        $firstProfile = CreatorProfile::factory()->create(['creator_party_id' => $first->id, 'slug' => 'a-first']);
        $secondProfile = CreatorProfile::factory()->create(['creator_party_id' => $second->id, 'slug' => 'b-second']);

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $options = app(ListsCreators::class)->options();
            $partyQueries = array_filter(DB::getQueryLog(), fn (array $query): bool => preg_match('/\bfrom\s+["`]?parties\b/i', $query['query']) === 1);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertSame([
            ['id' => $firstProfile->id, 'name' => 'First Creator'],
            ['id' => $secondProfile->id, 'name' => 'Second Creator'],
        ], $options);
        $this->assertCount(1, $partyQueries);
    }

    public function test_creator_search_and_active_reads_project_public_fields(): void
    {
        $party = Party::factory()->create(['display_name' => 'Projection Test Creator']);
        $profile = CreatorProfile::factory()->create([
            'creator_party_id' => $party->id,
            'slug' => 'projection-test-creator',
            'bio' => 'Public creator biography',
        ]);
        $creators = app(ListsCreators::class);

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $this->assertSame([], $creators->search('projection', 0));
            $this->assertSame([], $creators->active(0));
            $this->assertSame([], DB::getQueryLog());

            $search = $creators->search('projection test creator', 1);
            $active = $creators->active(1);
            $reads = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains(strtolower($query['query']), 'from "creator_profiles"'));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertCount(2, $reads);
        foreach ($reads as $read) {
            $this->assertStringNotContainsString('select *', strtolower($read['query']));
        }

        $this->assertSame($profile->id, $search[0]->id);
        $this->assertSame($profile->id, $active[0]->id);
        $this->assertSame($party->display_name, $search[0]->name);
        $this->assertSame('Public creator biography', $active[0]->bio);
        $this->assertNotEmpty($active[0]->imageUrl);
    }

    public function test_creator_directory_batches_display_names_for_the_current_page(): void
    {
        $first = Party::factory()->create(['display_name' => 'First Directory Creator']);
        $second = Party::factory()->create(['display_name' => 'Second Directory Creator']);
        CreatorProfile::factory()->create(['creator_party_id' => $first->id]);
        CreatorProfile::factory()->create(['creator_party_id' => $second->id]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            Livewire::test(CreatorExplorer::class)
                ->assertSee('First Directory Creator')
                ->assertSee('Second Directory Creator')
                ->assertViewHas('creatorNames', fn (array $names): bool => ($names[$first->id] ?? null) === 'First Directory Creator'
                    && ($names[$second->id] ?? null) === 'Second Directory Creator');

            $nameQueries = array_filter(DB::getQueryLog(), fn (array $query): bool => preg_match('/^select\s+["`]?display_name["`]?(?:\s*,\s*["`]?id["`]?)?\s+from\s+["`]?parties\b/i', $query['query']) === 1);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertCount(1, $nameQueries);
    }

    public function test_campaign_search_and_recent_reads_project_public_fields(): void
    {
        $party = Party::factory()->create(['display_name' => 'Projection Test Client']);
        $campaign = Campaign::query()->create([
            'client_party_id' => $party->id,
            'advertiser_party_id' => $party->id,
            'name' => 'Projection campaign',
            'campaign_code' => 'projection-campaign',
            'slug' => 'projection-campaign',
            'summary' => 'A public campaign summary',
            'starts_on' => '2026-03-10',
            'published_at' => now(),
        ]);

        $campaigns = app(ListsCampaigns::class);
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $this->assertSame([], $campaigns->search('projection', 0));
            $this->assertSame([], $campaigns->recent(0));
            $this->assertSame([], DB::getQueryLog());

            $search = $campaigns->search('projection test client', 1);
            $recent = $campaigns->recent(1);
            $reads = array_values(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains(strtolower($query['query']), 'from "campaigns"')));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertCount(2, $reads);
        foreach ($reads as $read) {
            $this->assertStringNotContainsString('select *', strtolower($read['query']));
        }

        $this->assertSame($campaign->id, $search[0]['id']);
        $this->assertSame($campaign->id, $recent[0]['id']);
        $this->assertSame($party->id, $search[0]['client_id']);
        $this->assertSame('A public campaign summary', $recent[0]['description']);
        $this->assertSame(2026, $recent[0]['year']);
    }

    public function test_work_page_aggregates_published_campaigns_without_hydrating_records(): void
    {
        $first = Party::factory()->create(['slug' => 'first-work-client']);
        $second = Party::factory()->create(['slug' => 'second-work-client']);

        foreach ([
            [$first, 'Radio', true],
            [$first, 'Radio', true],
            [$first, 'Outdoor', true],
            [$second, 'Radio', true],
            [$second, null, true],
            [$second, '', true],
            [$second, 'Print', false],
        ] as $index => [$party, $medium, $published]) {
            Campaign::query()->create([
                'client_party_id' => $party->id,
                'advertiser_party_id' => $party->id,
                'name' => 'Campaign '.$index,
                'campaign_code' => 'aggregate-'.$index,
                'slug' => 'aggregate-'.$index,
                'medium' => $medium,
                'published_at' => $published ? now() : null,
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $data = app(PublicController::class)->work()->getData();
            $reads = array_values(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains(strtolower($query['query']), 'from "campaigns"')));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertEquals(['first-work-client' => 3, 'second-work-client' => 3], $data['campaignCounts']->all());
        $this->assertSame(6, $data['stats']['campaigns']);
        $this->assertSame(2, $data['stats']['mediums']);
        $this->assertCount(1, $reads);
        $this->assertStringContainsString('count(*)', strtolower($reads[0]['query']));
        $this->assertStringContainsString('group by', strtolower($reads[0]['query']));
        $this->assertStringNotContainsString('select *', strtolower($reads[0]['query']));
    }

    public function test_work_explorer_filters_complete_calendar_years(): void
    {
        $party = Party::factory()->create(['display_name' => 'Archive Test Client']);

        foreach (['2025-12-31', '2026-01-01', '2026-12-31', '2027-01-01'] as $date) {
            Campaign::query()->create([
                'client_party_id' => $party->id,
                'advertiser_party_id' => $party->id,
                'name' => 'Archive '.$date,
                'campaign_code' => 'archive-'.$date,
                'slug' => 'archive-'.$date,
                'starts_on' => $date,
                'published_at' => now(),
            ]);
        }

        Livewire::test(WorkExplorer::class)
            ->assertViewHas('years', fn ($years): bool => $years->all() === [2027, 2026, 2025])
            ->set('search', 'archive')
            ->set('year', '2026')
            ->assertViewHas('total', 2)
            ->assertSee('Archive 2026-01-01')
            ->assertSee('Archive 2026-12-31')
            ->assertDontSee('Archive 2025-12-31')
            ->assertDontSee('Archive 2027-01-01')
            ->set('year', '2026-invalid')
            ->assertViewHas('total', 0)
            ->call('clearFilters')
            ->assertViewHas('total', 4);
    }

    public function test_public_routes_render_the_redesigned_experience(): void
    {
        $media = $this->createMediaOffer([
            'name' => 'Test Billboard',
            'slug' => 'test-billboard',
            'short_description' => 'A test outdoor opportunity.',
        ], [
            'medium' => 'Outdoor',
            'location_label' => 'Klang Valley',
        ]);

        foreach ([
            '/',
            '/media',
            '/offers/test-billboard',
            '/media/owners',
            '/media/owners/media-prima',
            '/media/owners/media-prima/tv3',
            '/search',
            '/search?q=test',
            '/campaign-plans',
            '/media-advisor',
            '/quote-builder',
            '/creators',
            '/creators/join',
            '/services',
            '/solutions',
            '/portfolio',
            '/work',
            '/about',
            '/contact',
            '/list-your-space',
            '/privacy',
            '/terms',
        ] as $path) {
            $this->get($path)->assertOk();
        }

        $this->get('/offers/test-billboard')->assertSee($media->name);
    }

    public function test_work_and_about_use_genuine_archive_film_stills(): void
    {
        $this->get(route('work.index'))
            ->assertOk()
            ->assertSee('work-film-feature')
            ->assertSee('id="archive"', false);
        $this->get(route('about'))
            ->assertOk()
            ->assertSee('assets/work/covers/jwp-psa-kl.webp')
            ->assertSee('assets/work/covers/st-nlko-2025-highlight.webp');
    }

    public function test_services_editorial_page_preserves_all_capabilities_and_real_work(): void
    {
        $this->seed(ServiceSeeder::class);

        $response = $this->get(route('services'))
            ->assertOk()
            ->assertSee('Good ideas.')
            ->assertSee('Real impact.')
            ->assertSee('Media Planning & Buying')
            ->assertSee('Branding & Creative Studio')
            ->assertSee('AI Video & Image Production')
            ->assertSee('Websites & Conversion Systems')
            ->assertSee('Creator & Influencer Campaigns')
            ->assertSee('Media Asset Monetisation')
            ->assertSee('AI Seminars & Corporate Training')
            ->assertSee('Campaign Analytics & Automation')
            ->assertSee('Typical deliverables')
            ->assertSee(route('advisor', ['objective' => 'launch']))
            ->assertSee(route('advisor', ['objective' => 'leads']))
            ->assertSee(route('assets.join'))
            ->assertSee('Develop my team’s skills')
            ->assertSee('assets/work/covers/jwp-psa-kl.webp')
            ->assertSee('#work-media-kpj-2025-10-02', false);

        foreach (['planning', 'creative', 'ai-production', 'technology', 'creators', 'placements', 'training', 'measurement'] as $anchor) {
            $this->assertSame(1, substr_count($response->getContent(), 'id="'.$anchor.'"'));
        }

        $this->assertSame(8, substr_count($response->getContent(), '<details class="services-detail">'));
    }

    public function test_solution_objectives_link_to_matching_strategy_briefs(): void
    {
        $this->get(route('solutions'))
            ->assertOk()
            ->assertSee(route('advisor', ['objective' => 'leads']))
            ->assertSee(route('advisor', ['objective' => 'launch']));
    }

    public function test_homepage_connects_media_discovery_to_campaign_workspaces(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Discover, Compare')
            ->assertSee('Media Rate Exchange')
            ->assertSee('Proposal Studio')
            ->assertSee('4.3 million')
            ->assertSee('Source: Media Prima Audio')
            ->assertSee('assets/home/hot-fm-activation.webp')
            ->assertSee('assets/home/tv3-newsroom.webp')
            ->assertSee('assets/home/big-tree-klcc.webp')
            ->assertSee('assets/home/sinar-editorial.webp')
            ->assertSee('assets/work/covers/jwp-psa-kl.webp')
            ->assertSee('assets/work/covers/kpj-2025-10-02-highlight.webp')
            ->assertSee('#work-media-jwp-psa-kl', false)
            ->assertSee('action="'.route('search').'"', false)
            ->assertSee(route('media.channel', ['media-prima', 'hot-fm']))
            ->assertSee(route('media.owner', 'astro'))
            ->assertSee(route('advisor'))
            ->assertSee(route('plans.index'))
            ->assertSee(route('quote.builder'))
            ->assertDontSee('hero-city-mobile-bg-640.webp');

        $this->get('/search?q=Bekpes')->assertOk()->assertSee('Bekpes Hot')
            ->assertSee('#hotfm-programme-bekpes-hot', false);
        $this->get('/search?q=Media+Prima')->assertOk()->assertSee('Media Prima Berhad')
            ->assertSee(route('media.owner', 'media-prima'));
        $this->get('/search?q=Keymi')->assertOk()->assertSee('FYP@Hot');
    }

    public function test_work_page_exposes_every_playable_archive_asset(): void
    {
        $response = $this->get('/work');

        $response->assertOk()
            ->assertSee('Work that speaks for')
            ->assertSee('work-next-campaign-mobile.jpg');

        foreach (ClientWork::media() as $item) {
            $response->assertSee('id="work-media-'.$item['key'].'"', false)
                ->assertSee(route('work.media', $item['key']));
        }

        $this->assertFileExists(public_path('assets/img/work-next-campaign.jpg'));
        $this->assertFileExists(public_path('assets/img/work-next-campaign-mobile.jpg'));
    }

    public function test_about_page_keeps_the_responsive_story_and_client_roster_available(): void
    {
        $response = $this->get('/about');

        $response->assertOk()
            ->assertSee('name="viewport"', false)
            ->assertSee('about-editorial-kl-mobile.jpg')
            ->assertSee('760w')
            ->assertSee('about-editorial-kl.jpg')
            ->assertSee('1672w')
            ->assertSee('class="about-hero__break"', false)
            ->assertSee('class="about-future__actions"', false)
            ->assertSee('class="about-client-disclosure"', false)
            ->assertSee('45 organisations');

        $groups = require resource_path('data/about-clients.php');

        foreach ($groups as $group) {
            foreach ($group['clients'] as $client) {
                $response->assertSee($client['name']);
            }
        }

        $this->assertFileExists(public_path('assets/img/about-editorial-kl-mobile.jpg'));
        $this->assertFileExists(public_path('assets/img/about-editorial-kl.jpg'));
    }

    public function test_global_search_finds_media_and_creators(): void
    {
        $this->createMediaOffer([
            'name' => 'Searchable Billboard',
            'slug' => 'searchable-billboard',
        ]);

        $party = Party::factory()->create(['display_name' => 'Searchable Creator']);
        CreatorProfile::factory()->create([
            'creator_party_id' => $party->id,
            'slug' => 'searchable-creator',
        ]);

        $this->get('/search?q=searchable')
            ->assertOk()
            ->assertSee('Searchable Billboard')
            ->assertSee('Searchable Creator');
    }

    public function test_media_explorer_filters_and_clears_from_url_state(): void
    {
        $this->createMediaOffer(['name' => 'Radio One', 'slug' => 'radio-one'], ['medium' => 'Radio']);
        $this->createMediaOffer(['name' => 'Outdoor One', 'slug' => 'outdoor-one'], ['medium' => 'Outdoor']);

        Livewire::test(MediaExplorer::class)
            ->set('medium', 'Radio')
            ->assertSee('Radio One')
            ->assertDontSee('Outdoor One')
            ->call('clearFilters')
            ->assertSet('medium', 'all')
            ->assertSet('channel', 'all')
            ->assertSet('budget', 'any');
    }

    public function test_media_explorer_facets_exclude_unavailable_catalogue_products(): void
    {
        $publicOwner = Party::factory()->create(['display_name' => 'Public Facet Owner']);
        $draftOwner = Party::factory()->create(['display_name' => 'Draft Facet Owner']);
        $this->createMediaOffer(['name' => 'Public Facet Product'], [
            'media_owner_party_id' => $publicOwner->id,
            'channel_label' => 'Public Facet Channel',
            'location_label' => 'Public Facet Location',
        ]);
        $this->createMediaOffer(['name' => 'Draft Facet Product', 'status' => 'draft'], [
            'media_owner_party_id' => $draftOwner->id,
            'channel_label' => 'Draft Facet Channel',
            'location_label' => 'Draft Facet Location',
        ]);

        Livewire::test(MediaExplorer::class)
            ->assertSee('Public Facet Channel')
            ->assertSee('Public Facet Location')
            ->assertSee('Public Facet Owner')
            ->assertDontSee('Draft Facet Channel')
            ->assertDontSee('Draft Facet Location')
            ->assertDontSee('Draft Facet Owner');
    }

    public function test_media_explorer_filters_by_platform_and_media_owner(): void
    {
        $owner = Party::factory()->create([
            'slug' => 'test-media-owner',
            'display_name' => 'Test Media Owner',
        ]);

        $this->createMediaOffer([
            'name' => 'Owner Billboard',
            'slug' => 'owner-billboard',
            'is_featured' => true,
        ], [
            'medium' => 'Outdoor',
            'media_owner_party_id' => $owner->id,
            'channel_label' => 'Test Billboard Channel',
            'location_label' => 'Test Billboard Location',
            'pricing_mode' => 'fixed',
            'price_from' => 1200,
        ]);

        $this->createMediaOffer(['name' => 'Unowned Billboard', 'slug' => 'unowned-billboard'], ['media_owner_party_id' => null]);

        Livewire::test(MediaExplorer::class)
            ->set('owner', 'test-media-owner')
            ->assertSee('Owner Billboard')
            ->assertSee('Test Media Owner')
            ->assertSee('Test Billboard Channel')
            ->assertSee('Test Billboard Location')
            ->assertSee('Indicative from RM 1,200')
            ->assertSee('Featured')
            ->assertDontSee('Unowned Billboard')
            ->set('search', 'test billboard channel')
            ->assertSee('Owner Billboard')
            ->set('location', 'Test Billboard Location')
            ->assertSee('Owner Billboard')
            ->set('budget', '1000')
            ->assertDontSee('Owner Billboard')
            ->set('budget', '5000')
            ->assertSee('Owner Billboard')
            ->set('platform', 'digital')
            ->assertDontSee('Owner Billboard')
            ->set('platform', 'all')
            ->set('owner', 'unknown-owner')
            ->assertDontSee('Owner Billboard')
            ->assertDontSee('Unowned Billboard');
    }

    public function test_quote_builder_creates_a_request_not_a_booking(): void
    {
        Party::factory()->create(['slug' => 'ra-media-relations', 'display_name' => 'RA Media Relations Sdn Bhd']);

        $media = $this->createMediaOffer([
            'name' => 'Test Radio Spot',
            'slug' => 'test-radio-spot',
        ], [
            'medium' => 'Radio',
            'pricing_mode' => 'on_request',
        ]);

        Livewire::test(QuoteBuilder::class)
            ->call('add', $media->id)
            ->set('name', 'Test Buyer')
            ->set('email', 'buyer@example.com')
            ->set('consent', true)
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('reference', fn ($reference) => str_starts_with($reference, 'DM-'));

        $this->assertDatabaseHas('quotes', ['status' => 'requested']);
        $this->assertDatabaseCount('enquiries', 1);
        $this->assertDatabaseCount('quote_lines', 1);
    }

    public function test_advisor_generates_a_catalogue_grounded_strategy(): void
    {
        $this->createMediaOffer([
            'name' => 'Advisor Radio Spot',
            'slug' => 'advisor-radio-spot',
        ], [
            'medium' => 'Radio',
            'location_label' => 'Klang Valley',
            'price_from' => 12000,
            'pricing_mode' => 'fixed',
        ]);

        Livewire::test(MediaAdvisor::class)
            ->set('objective', 'leads')
            ->set('budgetAmount', '50000')
            ->set('regions', ['Klang Valley'])
            ->set('languages', ['Malay', 'English'])
            ->call('generate')
            ->assertHasNoErrors()
            ->assertSet('generated', true)
            ->assertSee('Advisor Radio Spot');

        $this->assertDatabaseCount('advisor_sessions', 1);
        $this->assertDatabaseCount('advisor_messages', 1);
    }

    public function test_advisor_submits_a_brief_for_senior_planner_review(): void
    {
        $this->createMediaOffer([
            'name' => 'Advisor Billboard',
            'slug' => 'advisor-billboard',
        ], [
            'medium' => 'Outdoor',
            'location_label' => 'Klang Valley',
        ]);

        Livewire::test(MediaAdvisor::class)
            ->set('objective', 'awareness')
            ->set('budgetAmount', '80000')
            ->call('generate')
            ->set('requesterName', 'Test Planner')
            ->set('requesterEmail', 'planner@example.com')
            ->set('consent', true)
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('submitted', true)
            ->call('submit')
            ->assertSet('submitted', true);

        $this->assertDatabaseHas('enquiries', ['source' => 'media_advisor']);
        $this->assertDatabaseCount('enquiries', 1);

        $session = AdvisorSession::query()->firstOrFail();
        $originalEnquiry = $session->enquiry_id;
        $partyCount = Party::query()->count();

        $retry = app(SubmitAdvisorBrief::class)->handle($session, ['name' => 'Retry', 'email' => 'retry@example.com'], true);

        $this->assertSame($originalEnquiry, $retry->enquiry_id);
        $this->assertSame('Test Planner', $retry->requester_name);
        $this->assertDatabaseCount('enquiries', 1);
        $this->assertDatabaseCount('parties', $partyCount);
    }

    public function test_contact_intake_uses_unique_slugs_without_claiming_directory_identifiers(): void
    {
        $parties = app(ManagesParties::class);
        $data = ['name' => 'RA Media Relations', 'company' => 'RA Media Relations'];

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $first = $parties->createWithContact($data);
            $second = $parties->createWithContact($data);
            $slugReads = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains(strtolower($query['query']), 'select') && str_contains(strtolower($query['query']), '"parties"') && str_contains(strtolower($query['query']), '"slug"'));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertSame([], $slugReads);
        $this->assertNotSame($first->value, $second->value);
        $slugs = Party::query()->pluck('slug')->all();
        $this->assertCount(4, $slugs);
        $this->assertCount(4, array_unique($slugs));
        foreach ($slugs as $slug) {
            $this->assertStringStartsWith('intake-ra-media-relations-', $slug);
        }

        $this->assertDatabaseMissing('parties', ['slug' => 'ra-media-relations']);
        $this->assertDatabaseCount('organizations', 2);
        $this->assertDatabaseCount('party_relationships', 2);
    }

    public function test_contact_form_saves_a_consented_enquiry(): void
    {
        $this->configureContactTurnstile();
        Http::preventStrayRequests();
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response([
                'success' => true,
                'action' => 'contact',
                'hostname' => 'duniamedia.test',
            ]),
        ]);

        Livewire::test(ContactForm::class)
            ->set('name', 'Test Contact')
            ->set('email', 'contact@example.com')
            ->set('message', 'We would like to discuss a campaign for a new product launch.')
            ->set('consent', true)
            ->set('turnstileToken', 'verified-contact-token')
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('submitted', true)
            ->assertSet('turnstileToken', '')
            ->call('submit')
            ->assertSet('submitted', true);

        $this->assertDatabaseCount('enquiries', 1);
        $this->assertDatabaseCount('parties', 1);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
            && $request['secret'] === 'test-secret'
            && $request['response'] === 'verified-contact-token');
        $this->assertDatabaseHas('enquiries', ['source' => 'contact']);
    }

    public function test_contact_form_rolls_back_contact_when_enquiry_registration_fails(): void
    {
        $this->configureContactTurnstile();
        Http::preventStrayRequests();
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response([
                'success' => true,
                'action' => 'contact',
                'hostname' => 'duniamedia.test',
            ]),
        ]);
        $this->mock(RecordsEnquiries::class, function ($mock): void {
            $mock->shouldReceive('record')->once()->andThrow(new \RuntimeException('Enquiry registration failed.'));
        });

        try {
            Livewire::test(ContactForm::class)
                ->set('name', 'Rollback Contact')
                ->set('email', 'rollback@example.com')
                ->set('message', 'We would like to discuss a campaign.')
                ->set('consent', true)
                ->set('turnstileToken', 'verified-contact-token')
                ->call('submit');

            $this->fail('Enquiry failure should propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Enquiry registration failed.', $exception->getMessage());
        }

        $this->assertDatabaseCount('parties', 0);
        $this->assertDatabaseCount('enquiries', 0);
    }

    public function test_public_contact_details_are_hidden_from_automated_collection(): void
    {
        foreach ([route('contact'), route('about')] as $url) {
            $this->get($url)
                ->assertOk()
                ->assertDontSee('ramediarelations@gmail.com')
                ->assertDontSee('ifa@ramediaco.org')
                ->assertDontSee('+60193894889')
                ->assertDontSee('+60 19 389 4889')
                ->assertDontSee('mailto:ramediarelations')
                ->assertDontSee('tel:+60193894889')
                ->assertSee('data-protected-contact', false);
        }

        preg_match('/data-contact-payload="([^"]+)"/', $this->get(route('contact'))->getContent(), $matches);

        $this->assertNotEmpty($matches);
        $payload = json_decode(strrev((string) base64_decode($matches[1], true)), true);
        $this->assertIsArray($payload);
        $this->assertSame('+60193894889', $payload['value']);
        $this->assertSame('+60 19 389 4889', $payload['display']);
    }

    public function test_contact_form_rejects_a_missing_turnstile_token(): void
    {
        $this->configureContactTurnstile();
        Http::preventStrayRequests();
        Http::fake(['https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response()]);

        Livewire::test(ContactForm::class)
            ->set('name', 'Test Contact')
            ->set('email', 'contact@example.com')
            ->set('message', 'We would like to discuss a campaign.')
            ->set('consent', true)
            ->call('submit')
            ->assertHasErrors(['turnstileToken' => 'required'])
            ->assertSet('submitted', false);

        Http::assertNothingSent();
        $this->assertDatabaseCount('enquiries', 0);
        $this->assertDatabaseMissing('parties', ['display_name' => 'Test Contact']);
    }

    #[DataProvider('rejectedTurnstileResponses')]
    public function test_contact_form_rejects_unsuccessful_turnstile_verification(array $payload, int $status): void
    {
        $this->configureContactTurnstile();
        Http::preventStrayRequests();
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response($payload, $status),
        ]);

        Livewire::test(ContactForm::class)
            ->set('name', 'Test Contact')
            ->set('email', 'contact@example.com')
            ->set('message', 'We would like to discuss a campaign.')
            ->set('consent', true)
            ->set('turnstileToken', 'unverified-token')
            ->call('submit')
            ->assertHasErrors(['turnstileToken'])
            ->assertDispatched('contact-turnstile-reset')
            ->assertSet('submitted', false)
            ->assertSet('turnstileToken', '');

        Http::assertSentCount(1);
        $this->assertDatabaseCount('enquiries', 0);
        $this->assertDatabaseMissing('parties', ['display_name' => 'Test Contact']);
    }

    public static function rejectedTurnstileResponses(): array
    {
        return [
            'invalid token' => [['success' => false, 'error-codes' => ['invalid-input-response']], 200],
            'expired or replayed token' => [['success' => false, 'error-codes' => ['timeout-or-duplicate']], 200],
            'wrong action' => [['success' => true, 'action' => 'other', 'hostname' => 'duniamedia.test'], 200],
            'wrong hostname' => [['success' => true, 'action' => 'contact', 'hostname' => 'other.test'], 200],
            'upstream outage' => [[], 503],
        ];
    }

    public function test_contact_form_fails_closed_without_turnstile_credentials(): void
    {
        config(['turnstile.site_key' => null, 'turnstile.secret_key' => null]);
        Http::preventStrayRequests();
        Http::fake(['https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response()]);

        Livewire::test(ContactForm::class)
            ->set('name', 'Test Contact')
            ->set('email', 'contact@example.com')
            ->set('message', 'We would like to discuss a campaign.')
            ->set('consent', true)
            ->set('turnstileToken', 'forged-token')
            ->call('submit')
            ->assertHasErrors(['turnstileToken'])
            ->assertSet('submitted', false);

        Http::assertNothingSent();
        $this->assertDatabaseCount('enquiries', 0);
    }

    public function test_contact_form_fails_closed_without_an_approved_turnstile_hostname(): void
    {
        $this->configureContactTurnstile();
        config(['turnstile.hostname' => '']);
        Http::preventStrayRequests();
        Http::fake(['https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response()]);

        Livewire::test(ContactForm::class)
            ->set('name', 'Test Contact')
            ->set('email', 'contact@example.com')
            ->set('message', 'We would like to discuss a campaign.')
            ->set('consent', true)
            ->set('turnstileToken', 'unverified-token')
            ->call('submit')
            ->assertHasErrors(['turnstileToken'])
            ->assertSet('submitted', false);

        Http::assertNothingSent();
        $this->assertDatabaseCount('enquiries', 0);
        $this->assertDatabaseMissing('parties', ['display_name' => 'Test Contact']);
    }

    public function test_contact_form_fails_closed_when_turnstile_cannot_be_reached(): void
    {
        $this->configureContactTurnstile();
        Http::preventStrayRequests();
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::failedConnection(),
        ]);

        Livewire::test(ContactForm::class)
            ->set('name', 'Test Contact')
            ->set('email', 'contact@example.com')
            ->set('message', 'We would like to discuss a campaign.')
            ->set('consent', true)
            ->set('turnstileToken', 'unverified-token')
            ->call('submit')
            ->assertHasErrors(['turnstileToken'])
            ->assertDispatched('contact-turnstile-reset')
            ->assertSet('submitted', false);

        $this->assertDatabaseCount('enquiries', 0);
        $this->assertDatabaseMissing('parties', ['display_name' => 'Test Contact']);
    }

    private function configureContactTurnstile(): void
    {
        config([
            'turnstile.site_key' => 'test-site-key',
            'turnstile.secret_key' => 'test-secret',
            'turnstile.hostname' => 'duniamedia.test',
        ]);
    }

    public function test_creator_profile_has_public_media_kit_and_creator_specific_enquiry(): void
    {
        $party = Party::factory()->create(['display_name' => 'Profile Creator']);
        $profile = CreatorProfile::factory()->create([
            'creator_party_id' => $party->id,
            'slug' => 'profile-creator',
            'social_platform' => 'TikTok',
            'handle' => '@profile_creator',
        ]);

        $this->get(route('creators.index'))
            ->assertOk()
            ->assertSee(route('creators.show', $profile->slug));

        $this->get(route('creators.show', $profile->slug))
            ->assertOk()
            ->assertSee('Profile Creator')
            ->assertSee('@profile_creator')
            ->assertSee('https://www.tiktok.com/@profile_creator')
            ->assertSee('Enquire about current audience insights.')
            ->assertSee('Content focus')
            ->assertSee(route('contact', ['creator' => $profile->slug]).'#enquiry')
            ->assertDontSee('Metrics as of');

        $this->get(route('search', ['q' => '@profile_creator']))
            ->assertOk()
            ->assertSee(route('creators.show', $profile->slug));

        $this->get(route('contact', ['creator' => $profile->slug]))
            ->assertOk()
            ->assertSee('I would like to discuss a collaboration with Profile Creator.');
    }

    public function test_creator_profile_rejects_unverified_paused_and_demo_profiles(): void
    {
        foreach ([
            ['slug' => 'pending-profile', 'verification_status' => 'pending'],
            ['slug' => 'paused-profile', 'status' => 'paused'],
            ['slug' => 'demo-creator-999'],
        ] as $attributes) {
            $profile = CreatorProfile::factory()->create($attributes);

            $this->get(route('creators.show', $profile->slug))->assertNotFound();
        }

        $this->get(route('creators.show', 'nonexistent-creator'))->assertNotFound();
        $this->get(route('creators.join'))->assertOk();
    }

    public function test_drqis_seed_is_idempotent_and_preserves_unverified_status(): void
    {
        $this->seed(DrqisCreatorSeeder::class);
        $this->seed(DrqisCreatorSeeder::class);

        $this->assertDatabaseCount('creator_profiles', 1);
        $this->assertDatabaseCount('creator_accounts', 1);
        $this->assertDatabaseHas('creator_profiles', [
            'slug' => 'drqis',
            'handle' => '@drqis',
            'status' => 'pending',
            'verification_status' => 'pending',
        ]);
        $this->assertDatabaseHas('creator_accounts', [
            'handle' => '@drqis',
            'followers' => null,
            'average_views' => null,
            'engagement_rate' => null,
            'metrics_as_of' => null,
        ]);
        $this->get(route('creators.show', 'drqis'))->assertNotFound();

        $profile = CreatorProfile::query()->where('slug', 'drqis')->firstOrFail();
        $this->assertCount(1, $profile->getMedia('image'));
        $this->assertCount(2, $profile->getMedia('gallery'));

        app(WriteCreatorProfiles::class)->update($profile, [
            'status' => 'active',
            'verification_status' => 'verified',
            'verified_at' => now(),
        ]);

        $this->get(route('creators.show', 'drqis'))
            ->assertOk()
            ->assertSee('Dr Qistina')
            ->assertSee('Oral health education')
            ->assertSee('Dental care')
            ->assertSee('assets/creators/drqis/portrait-480.webp')
            ->assertSee('assets/creators/drqis/portrait-02-480.webp')
            ->assertSee('assets/creators/drqis/portrait-03-480.webp')
            ->assertSee('assets/creators/drqis/dental-still-life.webp')
            ->assertSee('https://www.tiktok.com/@drqis')
            ->assertDontSee('Metrics as of');

        $this->get(route('creators.index'))->assertOk()->assertSee(route('creators.show', 'drqis'));
    }

    public function test_creator_directory_keeps_filters_available_when_no_creators_match(): void
    {
        $party = Party::factory()->create(['display_name' => 'Verified Travel Creator']);
        CreatorProfile::factory()->create([
            'creator_party_id' => $party->id,
            'primary_niche' => 'Travel',
            'social_platform' => 'TikTok',
        ]);

        Livewire::test(CreatorExplorer::class)
            ->set('niche', 'Food')
            ->assertSee('No creators match your search.')
            ->assertSee('Clear filters')
            ->assertDontSee('Verified Travel Creator')
            ->call('clearFilters')
            ->assertSet('niche', 'all')
            ->assertSee('Verified Travel Creator')
            ->set('search', 'tiktok')
            ->assertSee('Verified Travel Creator')
            ->set('search', 'travel')
            ->assertSee('Verified Travel Creator');
    }

    public function test_creator_directory_excludes_seeded_demo_and_unverified_profiles(): void
    {
        $demo = Party::factory()->create(['display_name' => 'Seeded Demo Creator']);
        CreatorProfile::factory()->create([
            'creator_party_id' => $demo->id,
            'slug' => 'demo-creator-1',
        ]);
        $pending = Party::factory()->create(['display_name' => 'Pending Creator']);
        CreatorProfile::factory()->create([
            'creator_party_id' => $pending->id,
            'verification_status' => 'pending',
        ]);

        $this->get('/creators')
            ->assertOk()
            ->assertSee('Our creator network is growing.')
            ->assertDontSee('Seeded Demo Creator')
            ->assertDontSee('Pending Creator');
    }

    public function test_creator_application_rolls_back_contact_when_asset_registration_fails(): void
    {
        $this->mock(RegistersMediaAssets::class, function ($mock): void {
            $mock->shouldReceive('distributionPlatformId')->once()->andThrow(new \RuntimeException('Asset registration failed.'));
        });

        try {
            Livewire::test(CreatorJoin::class)
                ->set('name', 'Rollback Creator')
                ->set('email', 'rollback@example.com')
                ->set('handle', '@rollback')
                ->set('niche', 'Travel')
                ->set('consent', true)
                ->call('submit');

            $this->fail('Registration failure should propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Asset registration failed.', $exception->getMessage());
        }

        $this->assertDatabaseCount('parties', 0);
        $this->assertDatabaseCount('creator_profiles', 0);
    }

    public function test_creator_application_creates_a_pending_creator_profile(): void
    {
        Livewire::test(CreatorJoin::class)
            ->set('name', 'New Creator')
            ->set('email', 'creator@example.com')
            ->set('handle', '@newcreator')
            ->set('socialPlatform', 'TikTok')
            ->set('niche', 'Travel')
            ->set('followers', 12000)
            ->set('consent', true)
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('submitted', true)
            ->call('submit')
            ->assertSet('submitted', true);

        $this->assertDatabaseCount('creator_profiles', 1);
        $this->assertDatabaseCount('parties', 1);
        $this->assertDatabaseHas('creator_profiles', ['verification_status' => 'pending', 'status' => 'pending']);
        $this->assertDatabaseCount('creator_accounts', 1);
    }

    public function test_media_space_submission_creates_a_prospect_asset_and_enquiry(): void
    {
        Livewire::test(AssetOwnerForm::class)
            ->set('name', 'Space Owner')
            ->set('email', 'owner@example.com')
            ->set('asset_type', 'Building wall')
            ->set('location', 'Petaling Jaya')
            ->set('description', 'A large wall facing a busy road with good visibility.')
            ->set('consent', true)
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('submitted', true)
            ->call('submit')
            ->assertSet('submitted', true);

        $this->assertDatabaseCount('media_properties', 1);
        $this->assertDatabaseCount('media_assets', 1);
        $this->assertDatabaseCount('enquiries', 1);
        $this->assertDatabaseHas('media_properties', ['status' => 'prospect', 'property_type' => 'prospect']);
        $this->assertDatabaseHas('media_assets', ['status' => 'prospect']);
        $this->assertDatabaseHas('enquiries', ['source' => 'asset_submission']);
    }

    public function test_media_prima_owner_showcases_every_catalogue_channel_and_public_rate_card(): void
    {
        $this->createMediaOffer([
            'slug' => 'omnia-content-terhangat-2026',
            'name' => 'Media Prima television planner',
        ], ['medium' => 'TV & Broadcast']);
        $this->createMediaOffer([
            'slug' => 'klcc-snorkels-2024-big-tree',
            'name' => 'KLCC Snorkels',
        ]);
        $this->createMediaOffer([
            'slug' => 'wowshop-airtime-2025',
            'name' => 'Private commerce rate',
            'status' => 'draft',
        ]);

        Party::factory()->create(['slug' => 'media-prima', 'display_name' => 'Media Prima Berhad']);
        $owner = MediaDirectory::owner('media-prima');
        $response = $this->get(route('media.owner', 'media-prima'))
            ->assertOk()
            ->assertSee('One group. Every screen.')
            ->assertSee('Explore advertising opportunities')
            ->assertSee('33 brands & channels')
            ->assertSee('9 media categories')
            ->assertSee('assets/home/tv3-newsroom.webp')
            ->assertSee('assets/home/big-tree-klcc.webp')
            ->assertSee(route('offers.show', 'omnia-content-terhangat-2026'))
            ->assertSee(route('offers.show', 'klcc-snorkels-2024-big-tree'))
            ->assertDontSee(route('offers.show', 'wowshop-airtime-2025'))
            ->assertSee(route('media.index', ['owner' => 'media-prima']))
            ->assertSee(route('rates.index', ['owner' => 'media-prima']))
            ->assertSee('Build a cross-channel proposal');

        foreach ($owner['channels'] as $channel) {
            $response->assertSee(route('media.channel', ['media-prima', $channel['slug']]));
        }

        foreach ($owner['categories'] as $category) {
            $id = 'network-'.Str::slug($category['label']);
            $response->assertSee('href="#'.$id.'"', false)->assertSee('id="'.$id.'"', false);
        }

        $this->assertSame(count($owner['channels']), substr_count($response->getContent(), 'class="owner-editorial-brand"'));
        $this->get(route('media.owner', 'astro'))->assertOk()->assertSee('class="owner-editorial"', false);
    }

    public function test_media_prima_owner_remains_useful_without_rate_cards(): void
    {
        $this->get(route('media.owner', 'media-prima'))
            ->assertOk()
            ->assertSee('Request a media brief')
            ->assertSee('Explore the Media Prima network')
            ->assertSee(route('media.channel', ['media-prima', 'jom-heboh']))
            ->assertSee(route('media.channel', ['media-prima', 'podcast-utama']));
    }

    public function test_every_media_owner_uses_the_shared_editorial_layout(): void
    {
        $owners = MediaDirectory::owners();
        $editorial = require resource_path('data/media-owner-editorial.php');
        $this->assertEqualsCanonicalizing(array_keys($owners), array_keys($editorial));

        foreach ($owners as $slug => $owner) {
            $response = $this->get(route('media.owner', $slug))
                ->assertOk()
                ->assertSee('class="owner-editorial"', false)
                ->assertSee($owner['name'])
                ->assertSee($editorial[$slug]['tagline'])
                ->assertSee($editorial[$slug]['closing_title'])
                ->assertSee('Explore advertising opportunities')
                ->assertSee(route('quote.builder'))
                ->assertSee(route('contact'))
                ->assertDontSee('class="directory-hero"', false);

            $this->assertSame(count($owner['channels']), substr_count($response->getContent(), 'class="owner-editorial-brand"'));

            foreach ($owner['channels'] as $channel) {
                $response->assertSee(route('media.channel', [$slug, $channel['slug']]));
            }

            foreach ($owner['categories'] as $category) {
                $id = 'network-'.Str::slug($category['label']);
                $response->assertSee('href="#'.$id.'"', false)->assertSee('id="'.$id.'"', false);
            }

            foreach (['hero', 'closing_image'] as $key) {
                if (! empty($editorial[$slug][$key])) {
                    $this->assertFileExists(public_path($editorial[$slug][$key]));
                    $response->assertSee($editorial[$slug][$key]);
                }
            }

            foreach ($editorial[$slug]['capabilities'] ?? [] as $capability) {
                $response->assertSee($capability['title'])->assertSee($capability['body']);
            }

            $response->assertDontSee(route('media.index', ['owner' => $slug]), false);
        }

        $this->get(route('media.owner', 'unknown-owner'))->assertNotFound();
    }

    public function test_owner_marketplace_includes_direct_and_curated_public_inventory_only(): void
    {
        $owner = Party::factory()->create(['slug' => 'astro', 'display_name' => 'Astro Media Solutions']);
        $other = Party::factory()->create(['slug' => 'other-test-owner']);

        $this->createMediaOffer(['slug' => 'astro-direct-deck', 'name' => 'Astro direct deck'], ['media_owner_party_id' => $owner->id]);
        $this->createMediaOffer(['slug' => 'astro-video360-digital-2026', 'name' => 'Astro curated deck'], ['media_owner_party_id' => $other->id]);
        $this->createMediaOffer(['slug' => 'astro-private-deck', 'name' => 'Astro private deck', 'status' => 'draft'], ['media_owner_party_id' => $owner->id]);
        $this->createMediaOffer(['slug' => 'other-owner-deck', 'name' => 'Other owner deck'], ['media_owner_party_id' => $other->id]);

        $this->get(route('media.owner', 'astro'))
            ->assertOk()
            ->assertSee(route('offers.show', 'astro-direct-deck'))
            ->assertSee(route('offers.show', 'astro-video360-digital-2026'))
            ->assertDontSee(route('offers.show', 'astro-private-deck'))
            ->assertDontSee(route('offers.show', 'other-owner-deck'))
            ->assertSee(route('media.index', ['owner' => 'astro']))
            ->assertSee(route('rates.index', ['owner' => 'astro']));
    }

    public function test_media_owners_can_be_filtered_by_category_and_channel_name(): void
    {
        $this->get('/media/owners?category=transit')
            ->assertOk()
            ->assertSee('KTM Advertising Space')
            ->assertSee('KLIA')
            ->assertDontSee(route('media.owner', 'media-prima'), false);

        $this->get('/media/owners?category=television&q=TV3')
            ->assertOk()
            ->assertSee('Media Prima Berhad')
            ->assertDontSee(route('media.owner', 'ktm'), false);

        $this->get('/media/owners?category=transit&q=TV3')
            ->assertOk()
            ->assertSee('No media owners match your search.');
    }
}

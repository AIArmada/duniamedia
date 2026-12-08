<?php

namespace Tests\Feature;

use AIArmada\Cart\Events\CartDestroyed;
use AIArmada\Cart\Features\LiveCart\Models\CartModel;
use App\Features\Identity\Models\Party;
use App\Features\Identity\Models\User;
use App\Features\Sales\Api\CreatesCampaignPlans;
use App\Features\Sales\EntryPoints\Livewire\CampaignPlanBuilder;
use App\Features\Sales\EntryPoints\Livewire\CampaignPlans;
use App\Features\Sales\EntryPoints\Livewire\QuoteBuilder;
use App\Features\Sales\Models\Enquiry;
use App\Features\Sales\Support\CampaignPlans as PlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\Concerns\CreatesMediaOffers;
use Tests\TestCase;

class CampaignPlansTest extends TestCase
{
    use CreatesMediaOffers;
    use RefreshDatabase;

    public function test_a_user_can_keep_multiple_campaign_plans(): void
    {
        Livewire::test(CampaignPlans::class)
            ->set('name', 'Ramadan awareness')
            ->call('create');

        Livewire::test(CampaignPlans::class)
            ->set('name', 'Product launch')
            ->call('create');

        $this->assertDatabaseCount('carts', 2);
        $this->assertSame(1, CartModel::query()->where('metadata->name', 'Ramadan awareness')->count());
        $this->assertSame(2, CartModel::query()->count());
    }

    public function test_campaign_workspace_excludes_other_cart_instances_and_other_users(): void
    {
        $this->actingAs(User::query()->create([
            'name' => 'Campaign owner',
            'email' => 'campaign-owner@example.test',
            'password' => 'password',
        ]));
        $plans = app(PlanService::class);
        $plan = $plans->create('Own campaign plan');

        $ordinary = CartModel::query()->create([
            'identifier' => $plans->identifier(),
            'instance' => 'default',
            'metadata' => ['name' => 'Ordinary shopping cart'],
        ]);
        $otherUser = User::query()->create([
            'name' => 'Other campaign owner',
            'email' => 'other-campaign-owner@example.test',
            'password' => 'password',
        ]);
        $foreign = CartModel::query()->create([
            'identifier' => (string) $otherUser->getAuthIdentifier(),
            'instance' => 'plan-foreign',
            'metadata' => ['name' => 'Foreign campaign plan'],
        ]);

        $this->assertSame([$plan->id], $plans->all()->modelKeys());
        $this->assertNull($plans->find($ordinary->instance));
        $this->assertNull($plans->find($foreign->instance));

        Livewire::test(CampaignPlans::class)
            ->assertSee('Own campaign plan')
            ->assertDontSee('Ordinary shopping cart')
            ->assertDontSee('Foreign campaign plan')
            ->call('delete', $ordinary->instance)
            ->assertStatus(404);

        $this->assertDatabaseHas('carts', ['id' => $ordinary->id]);
        $this->assertDatabaseHas('carts', ['id' => $foreign->id]);
    }

    public function test_plan_writer_rejects_stale_converted_deleted_and_foreign_plans(): void
    {
        $plans = app(PlanService::class);
        $converted = $plans->create('Converted plan');
        $deleted = $plans->create('Deleted plan');
        $plans->markConverted($converted);
        $plans->delete($deleted);
        $foreign = CartModel::query()->create([
            'identifier' => 'foreign-identifier',
            'instance' => 'plan-foreign',
            'metadata' => ['name' => 'Foreign plan'],
        ]);

        foreach ([$converted, $deleted, $foreign] as $plan) {
            try {
                $plans->setDetails($plan, ['name' => 'Unauthorized update']);
                $this->fail('A stale or foreign plan must not be writable.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                $this->assertSame(404, $exception->getStatusCode());
            }
        }

        $this->assertDatabaseCount('carts', 2);
        $this->assertSame('Converted plan', $converted->fresh()->getMetadataValue('name'));
        $this->assertSame('Foreign plan', $foreign->fresh()->getMetadataValue('name'));
    }

    public function test_deleting_campaign_plan_dispatches_native_cart_destroyed_event(): void
    {
        $plans = app(PlanService::class);
        $plan = $plans->create('Plan to delete');
        $retained = $plans->create('Plan to keep');

        Event::fake([CartDestroyed::class]);

        $plans->delete($plan);

        $this->assertDatabaseMissing('carts', ['id' => $plan->id]);
        $this->assertDatabaseHas('carts', ['id' => $retained->id]);
        Event::assertDispatched(CartDestroyed::class, fn (CartDestroyed $event): bool => $event->identifier === $plan->identifier && $event->instance === $plan->instance);
    }

    public function test_campaign_builder_rejects_quantities_outside_the_proposal_limit(): void
    {
        $offering = $this->createMediaOffer(['price' => 100000], ['pricing_mode' => 'fixed']);
        $plans = app(PlanService::class);
        $plan = $plans->create('Bounded campaign plan');
        $plans->addOffering($plan, $offering);
        $itemId = $plans->summary($plan)['items']->first()->id;

        Livewire::test(CampaignPlanBuilder::class, ['instance' => $plan->instance])
            ->call('updateQuantity', $itemId, 10001)
            ->assertStatus(422);

        $this->assertSame(1, $plans->summary($plan->fresh())['items']->first()->quantity);
    }

    public function test_plan_builders_reject_malformed_product_ids_and_missing_items(): void
    {
        $plans = app(PlanService::class);
        $plan = $plans->create('Validation test');

        Livewire::test(CampaignPlanBuilder::class, ['instance' => $plan->instance])
            ->set('offeringId', 'not-a-uuid')
            ->call('addOffering')
            ->assertHasErrors(['offeringId' => 'uuid'])
            ->call('removeItem', 'missing-item')
            ->assertStatus(404);

        Livewire::test(QuoteBuilder::class, ['plan' => $plan->instance])
            ->set('offeringId', 'not-a-uuid')
            ->call('addOffering')
            ->assertHasErrors(['offeringId' => 'uuid'])
            ->call('updateQuantity', 'missing-item', 1)
            ->assertStatus(404);

        $this->assertTrue($plans->items($plan)->isEmpty());
    }

    public function test_mix_conversion_rejects_invalid_selection_without_creating_a_plan(): void
    {
        $inactive = $this->createMediaOffer(['status' => 'draft']);

        try {
            app(CreatesCampaignPlans::class)->createFromOfferings('Invalid mix', [
                ['product_id' => $inactive->id],
                ['product_id' => 'invalid-uuid'],
            ]);

            $this->fail('An unavailable selection must not create a campaign plan.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame('A campaign plan requires at least one active catalogue offering.', $exception->getMessage());
        }

        $this->assertDatabaseCount('carts', 0);
    }

    public function test_mix_conversion_skips_database_for_malformed_selection(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            app(CreatesCampaignPlans::class)->createFromOfferings('Invalid mix', [['product_id' => 'invalid']]);
            $this->fail('Malformed selection must be rejected.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame('A campaign plan requires at least one active catalogue offering.', $exception->getMessage());
            $this->assertSame([], DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertDatabaseCount('carts', 0);
    }

    public function test_mix_conversion_rolls_back_when_a_later_offering_fails(): void
    {
        $first = $this->createMediaOffer(['price' => 10000], ['pricing_mode' => 'fixed']);
        $second = $this->createMediaOffer(['price' => 20000], ['pricing_mode' => 'fixed']);

        $plans = \Mockery::mock(PlanService::class, [app(\App\Features\Sales\Persistence\WriteCampaignPlan::class)])->makePartial();
        $plans->shouldReceive('addPresentedOffering')->once()->withArgs(fn ($plan, $product, $offer, $quantity): bool => $product->id === $first->id)->passthru();
        $plans->shouldReceive('addPresentedOffering')->once()->withArgs(fn ($plan, $product, $offer, $quantity): bool => $product->id === $second->id)->andThrow(new \RuntimeException('Offering validation failed.'));
        $this->app->instance(PlanService::class, $plans);

        try {
            app(CreatesCampaignPlans::class)->createFromOfferings('Failed campaign', [
                ['product_id' => $first->id],
                ['product_id' => $second->id],
            ]);
            $this->fail('A failed mix must not leave a partial campaign plan.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Offering validation failed.', $exception->getMessage());
        }

        $this->assertDatabaseCount('carts', 0);
    }

    public function test_mix_conversion_preserves_product_quantities_and_filters_unavailable_products(): void
    {
        $first = $this->createMediaOffer(['price' => 10000], ['pricing_mode' => 'fixed']);
        $second = $this->createMediaOffer(['price' => 20000], ['pricing_mode' => 'fixed']);
        $inactive = $this->createMediaOffer(['status' => 'draft']);

        $receipt = app(CreatesCampaignPlans::class)->createFromOfferings('Mixed campaign', [
            ['product_id' => $second->id, 'quantity' => 2],
            ['product_id' => $inactive->id, 'quantity' => 1],
            ['product_id' => 'invalid-uuid', 'quantity' => 1],
            ['product_id' => $first->id, 'quantity' => 1],
            ['product_id' => $second->id, 'quantity' => 3],
        ]);

        $plans = app(PlanService::class);
        $plan = $plans->find($receipt->instance);
        $this->assertNotNull($plan);
        $items = $plans->summary($plan)['items']->values();

        $this->assertSame(2, $receipt->itemCount);
        $this->assertCount(2, $items);
        $this->assertEquals(
            [$second->id => 3, $first->id => 1],
            $items->mapWithKeys(fn ($item): array => [$item->attributes->get('product_id') => $item->quantity])->all(),
        );
    }

    public function test_campaign_workspace_shows_saved_totals_and_filters_plans(): void
    {
        $offering = $this->createMediaOffer(['price' => 100000], [
            'price_from' => 1000,
            'pricing_mode' => 'fixed',
        ]);
        $plans = app(PlanService::class);
        $launch = $plans->create('Product launch', ['objective' => 'Awareness']);
        $plans->addOffering($launch, $offering);
        $plans->applyDiscount($launch, 'Package saving', '10%');
        $plans->create('Ramadan campaign');

        Livewire::test(CampaignPlans::class)
            ->assertSee('RM 900.00')
            ->assertSee('RM 100.00')
            ->set('sort', 'name')
            ->assertSeeInOrder(['Product launch', 'Ramadan campaign'])
            ->set('search', 'awareness')
            ->assertSee('Product launch')
            ->assertDontSee('Ramadan campaign')
            ->set('search', 'no-matching-campaign')
            ->assertSee('No plans match your search.')
            ->assertSee('RM 900.00')
            ->set('search', '')
            ->assertSee('Ramadan campaign');
    }

    public function test_media_offerings_and_package_discounts_update_the_plan_total(): void
    {
        $offering = $this->createMediaOffer([
            'price' => 100000,
        ], [
            'price_from' => 1000,
            'pricing_mode' => 'fixed',
        ]);

        $plans = app(PlanService::class);
        $plan = $plans->create('Discount test');

        Livewire::test(CampaignPlanBuilder::class, ['instance' => $plan->instance])
            ->set('offeringId', $offering->id)
            ->call('addOffering')
            ->set('discountName', 'Three-channel package')
            ->set('discountValue', '10%')
            ->call('applyDiscount');

        $summary = $plans->summary($plan->fresh());

        $this->assertSame(100000, $summary['subtotal']);
        $this->assertSame(10000, $summary['discount']);
        $this->assertSame(90000, $summary['total']);
        $this->assertSame(1, $summary['items']->count());
    }

    public function test_proposal_media_uses_the_same_draft_when_reopened(): void
    {
        $offering = $this->createMediaOffer(['price' => 100000], ['pricing_mode' => 'fixed']);

        $component = Livewire::test(QuoteBuilder::class)->call('add', $offering->id)->assertHasNoErrors();
        $instance = $component->get('planInstance');

        Livewire::test(QuoteBuilder::class)
            ->assertSet('planInstance', $instance)
            ->assertSee($offering->name);

        $this->assertDatabaseCount('carts', 1);
    }

    public function test_a_saved_plan_can_be_converted_into_a_quote_request(): void
    {
        Party::factory()->create(['slug' => 'ra-media-relations', 'display_name' => 'RA Media Relations Sdn Bhd']);

        $offering = $this->createMediaOffer([
            'price' => 100000,
        ], [
            'price_from' => 1000,
            'pricing_mode' => 'fixed',
        ]);
        $plans = app(PlanService::class);
        $plan = $plans->create('Quote conversion', ['objective' => 'Awareness']);
        $plans->addOffering($plan, $offering, 3);
        $plans->applyDiscount($plan, 'Package saving', '10%');

        $itemId = $plans->summary($plan)['items']->first()->id;

        Livewire::test(QuoteBuilder::class, ['plan' => $plan->instance])
            ->assertSee('RM 2,700.00')
            ->call('updateQuantity', $itemId, 4)
            ->assertHasNoErrors()
            ->assertSee('RM 3,600.00')
            ->call('updateQuantity', $itemId, 3)
            ->assertHasNoErrors()
            ->set('name', 'Test Buyer')
            ->set('email', 'buyer@example.com')
            ->set('consent', true)
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSee('Proposal request received.')
            ->assertViewHas('options', [])
            ->assertViewHas('services', []);

        $this->assertDatabaseHas('quotes', ['status' => 'requested', 'subtotal_amount' => 3000]);
        $this->assertDatabaseHas('quote_lines', ['product_id' => $offering->id, 'quantity' => 3, 'unit_price' => 1000, 'line_total' => 3000]);
        $enquiry = Enquiry::query()->firstOrFail();
        $this->assertSame(30000, $enquiry->metadata['campaign']['discount_minor']);
        $this->assertSame(270000, $enquiry->metadata['campaign']['total_minor']);
        $this->assertNotNull($plan->fresh()->checked_out_at);
        $this->assertCount(0, $plans->all());
    }
}

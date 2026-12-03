<?php

namespace Tests\Feature;

use AIArmada\Inventory\Contracts\ScopedCapacityReservationServiceInterface;
use AIArmada\Inventory\Data\ScopedCapacityLine;
use AIArmada\Orders\Contracts\OrderFulfillment;
use AIArmada\Orders\Events\OrderCanceled;
use AIArmada\Orders\Features\Lifecycle\Actions\CreateOrder;
use AIArmada\Orders\Models\Order;
use AIArmada\Pricing\Models\Price;
use AIArmada\Pricing\Models\PriceList;
use App\Features\Catalog\Api\PresentsMedia;
use App\Features\Catalog\Api\PricesMedia;
use App\Features\Catalog\Api\ResolvesMediaProfiles;
use App\Features\Catalog\Models\MediaProperty;
use App\Features\Catalog\Models\Placement;
use App\Features\Catalog\Support\CataloguePricing;
use App\Features\Identity\Models\Party;
use App\Features\Inventory\Actions\EnsureCapacityPool;
use App\Features\Inventory\Api\ListsInventoryWindows;
use App\Features\Inventory\Api\ReservesCapacity;
use App\Features\Inventory\Models\InventoryPool;
use App\Features\Inventory\Models\InventoryWindow;
use App\Features\Inventory\Persistence\WriteInventoryPools;
use App\Features\Inventory\Persistence\WriteInventoryWindows;
use App\Features\Sales\Actions\RequestQuote;
use App\Features\Sales\EntryPoints\Livewire\QuoteBuilder;
use App\Features\Sales\Models\Quote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\CreatesMediaOffers;
use Tests\TestCase;

class PricingAndCapacityTest extends TestCase
{
    use CreatesMediaOffers;
    use RefreshDatabase;

    public function test_quote_uses_the_active_price_list(): void
    {
        Party::query()->create([
            'party_type' => 'organization',
            'display_name' => 'RA Media Relations Sdn Bhd',
            'slug' => 'ra-media-relations',
            'status' => 'active',
        ]);

        $product = $this->createMediaOffer([
            'name' => 'Priced Radio Spot',
            'slug' => 'priced-radio-spot',
        ], [
            'pricing_mode' => 'fixed',
            'price_from' => 1500,
        ]);

        $list = PriceList::query()->create([
            'name' => 'Dunia Media 2026 — MYR',
            'slug' => 'duniamedia-myr-2026',
            'currency' => 'MYR',
            'priority' => 10,
            'is_default' => true,
            'is_active' => true,
        ]);

        Price::query()->create([
            'price_list_id' => $list->id,
            'priceable_type' => $product->getMorphClass(),
            'priceable_id' => $product->id,
            'amount' => 150000,
            'currency' => 'MYR',
            'min_quantity' => 1,
        ]);

        Livewire::test(QuoteBuilder::class)
            ->call('add', $product->id)
            ->set('name', 'Test Buyer')
            ->set('email', 'buyer@example.com')
            ->set('consent', true)
            ->call('submit')
            ->assertHasNoErrors();

        $quote = Quote::query()->firstOrFail();

        $this->assertSame('1500.00', $quote->subtotal_amount);
        $this->assertSame('1500.00', $quote->lines()->firstOrFail()->unit_price);
        $this->assertTrue(app(CataloguePricing::class)->isCheckoutable($product->fresh()));
    }

    public function test_quote_request_rejects_invalid_amounts_and_preserves_minor_unit_totals(): void
    {
        $seller = Party::factory()->create();
        $product = $this->createMediaOffer();
        $line = [
            'product_id' => $product->id,
            'name' => 'Media',
            'unit_code' => 'spot',
            'unit_price_minor' => 29,
            'quantity' => 3,
            'rate_entry_id' => null,
        ];
        $request = app(RequestQuote::class);

        foreach ([
            ['unit_price_minor' => -1],
            ['quantity' => 0],
            ['quantity' => 2147483648],
            ['unit_price_minor' => 1000000000000000, 'quantity' => 1000],
        ] as $invalid) {
            try {
                $request->handle(['name' => 'Invalid Buyer'], $seller->id, 'Invalid quote', null, [$invalid + $line]);
                $this->fail('Invalid amounts must not create a quote.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('supported', $exception->getMessage());
            }
        }

        $this->assertDatabaseCount('quotes', 0);
        $this->assertDatabaseCount('enquiries', 0);

        $reference = $request->handle(['name' => 'Precise Buyer'], $seller->id, 'Precise quote', null, [$line, ['unit_price_minor' => 7, 'quantity' => 2] + $line]);
        $quote = Quote::query()->where('quote_number', $reference)->firstOrFail();

        $this->assertSame('1.01', $quote->subtotal_amount);
        $this->assertEqualsCanonicalizing(['0.87', '0.14'], $quote->lines->pluck('line_total')->all());
    }

    public function test_quote_request_persists_ungrouped_decimal_amounts(): void
    {
        $seller = Party::factory()->create();
        $product = $this->createMediaOffer();
        $reference = app(RequestQuote::class)->handle(
            buyer: ['name' => 'Money Buyer'],
            sellerPartyId: $seller->id,
            subject: 'Decimal amount',
            brief: null,
            lines: [[
                'product_id' => $product->id,
                'name' => 'Media',
                'unit_code' => 'spot',
                'unit_price_minor' => 123456,
                'quantity' => 3,
                'rate_entry_id' => null,
            ]],
        );

        $quote = Quote::query()->where('quote_number', $reference)->firstOrFail();
        $this->assertSame('3703.68', $quote->subtotal_amount);
        $line = $quote->lines()->firstOrFail();
        $this->assertSame('1234.56', $line->unit_price);
        $this->assertSame('3703.68', $line->line_total);
    }

    public function test_quote_request_batches_media_and_addon_lines(): void
    {
        $seller = Party::factory()->create();
        $product = $this->createMediaOffer();
        $lines = array_map(fn (int $index): array => [
            'product_id' => $product->id,
            'name' => 'Media '.$index,
            'unit_code' => 'spot',
            'unit_price_minor' => 2500,
            'quantity' => 2,
            'rate_entry_id' => null,
        ], range(1, 25));

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $reference = app(RequestQuote::class)->handle(
                buyer: ['name' => 'Batch Buyer', 'email' => 'batch@example.com'],
                sellerPartyId: $seller->id,
                subject: 'Batch request',
                brief: null,
                lines: $lines,
                addons: ['Creative', 'Production'],
            );
            $inserts = array_filter(DB::getQueryLog(), fn (array $query): bool => str_starts_with(strtolower($query['query']), 'insert into') && str_contains($query['query'], 'quote_lines'));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $quote = Quote::query()->where('quote_number', $reference)->firstOrFail();
        $this->assertCount(1, $inserts);
        $this->assertSame('1250.00', $quote->subtotal_amount);
        $this->assertSame(27, $quote->lines()->count());
        $this->assertSame(25, $quote->lines()->where('product_id', $product->id)->where('line_total', 50)->count());
        $this->assertSame(2, $quote->lines()->where('kind', 'addon')->whereNull('product_id')->whereNull('unit_code')->count());
    }

    public function test_quote_catalogue_details_are_batched_and_only_active_offers_are_available(): void
    {
        $fixed = $this->createMediaOffer(['price' => 100000], ['pricing_mode' => 'fixed', 'unit_code' => 'spot']);
        $request = $this->createMediaOffer([], ['pricing_mode' => 'on_request', 'unit_code' => 'month']);
        $inactive = $this->createMediaOffer(['status' => 'draft']);

        $available = app(PresentsMedia::class)->availableIds($fixed->id, $request->id, $inactive->id, $fixed->id, 'invalid');
        $this->assertEqualsCanonicalizing([$fixed->id, $request->id], $available);

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $details = app(PricesMedia::class)->quoteDetailsByProductIds($fixed->id, $request->id, $fixed->id, 'invalid');
            $profileQueries = array_filter(DB::getQueryLog(), fn (array $query): bool => preg_match('/^select\\s+\\*\\s+from\\s+["`]?media_profiles\\b/i', $query['query']) === 1);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertCount(1, $profileQueries);
        $this->assertSame(['unit_code' => 'spot', 'publicly_priced' => true], $details[$fixed->id]);
        $this->assertSame(['unit_code' => 'month', 'publicly_priced' => false], $details[$request->id]);
        $this->assertCount(2, $details);
    }

    public function test_pricing_and_profile_reads_reject_invalid_identifiers_without_queries(): void
    {
        $pricing = app(PricesMedia::class);
        $profiles = app(ResolvesMediaProfiles::class);

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $this->assertSame(0, $pricing->unitPriceMinor('invalid'));
            $this->assertFalse($pricing->isPubliclyPriced('invalid'));
            $this->assertFalse($pricing->isCheckoutable('invalid'));
            $this->assertNull($pricing->unitCode('invalid'));
            $this->assertNull($profiles->placementId('invalid'));
            $this->assertNull($profiles->inventoryWindowId('invalid'));
            $this->assertNull($profiles->medium('invalid'));
            $this->assertSame([], $profiles->bookingDetailsByProductIds('invalid'));
            $this->assertSame([], DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $offer = $this->createMediaOffer([], ['unit_code' => 'spot']);
        DB::enableQueryLog();

        try {
            $this->assertSame('spot', $pricing->unitCode($offer->id));
            $this->assertCount(1, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_inventory_window_search_matches_date_labels(): void
    {
        $pool = InventoryPool::query()->create([
            'placement_id' => (string) \Illuminate\Support\Str::uuid(),
            'unit_code' => 'spot',
            'capacity_model' => 'quantity',
        ]);
        $window = InventoryWindow::query()->create([
            'pool_id' => $pool->id,
            'starts_at' => '2026-05-01 00:00:00',
            'ends_at' => '2026-06-01 00:00:00',
            'capacity' => 1,
        ]);
        $windows = app(ListsInventoryWindows::class);

        $this->assertSame([$window->id => '2026-05-01 -> 2026-06-01'], $windows->searchOptions('2026-05'));
        $this->assertSame([$window->id => '2026-05-01 -> 2026-06-01'], $windows->searchOptions('2026-06-01'));
        $this->assertSame([], $windows->searchOptions('2027'));
    }

    public function test_capacity_provisioning_respects_zero_and_updates_without_discarding_holds(): void
    {
        $pool = InventoryPool::query()->create([
            'placement_id' => (string) \Illuminate\Support\Str::uuid(),
            'unit_code' => 'spot',
            'capacity_model' => 'quantity',
        ]);
        $window = InventoryWindow::query()->create([
            'pool_id' => $pool->id,
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
            'capacity' => 0,
        ]);

        $capacity = app(EnsureCapacityPool::class);
        $service = app(ScopedCapacityReservationServiceInterface::class);
        $keys = $capacity->handle($window);
        $this->assertSame(0, $keys['capacity']);
        $this->assertSame(0, $service->available($keys['resource_key'], $keys['scope_key']));

        $window->update(['capacity' => 3]);
        $this->assertSame(3, $capacity->handle($window)['capacity']);
        $service->reserve('resize-capacity-test', [new ScopedCapacityLine($keys['resource_key'], $keys['scope_key'], 2)], 600);
        $this->assertSame(1, $service->available($keys['resource_key'], $keys['scope_key']));

        $window->update(['capacity' => 4]);
        $capacity->handle($window);
        $this->assertSame(2, $service->available($keys['resource_key'], $keys['scope_key']));

        $window->update(['capacity' => 1]);

        try {
            $capacity->handle($window);
            $this->fail('Capacity cannot be reduced below existing holds.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Capacity cannot be reduced below reserved and committed demand.', $exception->getMessage());
        }

        $this->assertSame(2, $service->available($keys['resource_key'], $keys['scope_key']));
        $service->release('resize-capacity-test');
        $this->assertSame(1, $capacity->handle($window)['capacity']);
        $this->assertSame(1, $service->available($keys['resource_key'], $keys['scope_key']));
    }

    public function test_inventory_pool_identity_cannot_change_while_windows_exist(): void
    {
        $pools = app(WriteInventoryPools::class);
        $windows = app(WriteInventoryWindows::class);
        $placementId = (string) \Illuminate\Support\Str::uuid7();
        $pool = $pools->create([
            'placement_id' => $placementId,
            'unit_code' => 'spot',
            'capacity_model' => 'quantity',
        ]);
        $window = $windows->create([
            'pool_id' => $pool->id,
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
            'capacity' => 3,
        ]);

        foreach ([
            fn () => $pools->update($pool, ['placement_id' => (string) \Illuminate\Support\Str::uuid7()]),
            fn () => $pools->upsert(['id' => $pool->id], ['unit_code' => 'month']),
            fn () => $pools->update($pool, ['capacity_model' => 'exclusive']),
            fn () => $pools->delete($pool),
        ] as $mutation) {
            try {
                $mutation();
                $this->fail('A referenced inventory pool must retain its identity.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('An inventory pool with windows cannot be deleted or reassigned.', $exception->getMessage());
            }

            $this->assertDatabaseHas('inventory_pools', ['id' => $pool->id, 'placement_id' => $placementId, 'unit_code' => 'spot', 'capacity_model' => 'quantity']);
        }

        $pools->update($pool, ['base_capacity' => 4]);
        $this->assertDatabaseHas('inventory_pools', ['id' => $pool->id, 'base_capacity' => 4]);

        $windows->delete($window);
        $pools->delete($pool);
        $this->assertDatabaseMissing('inventory_pools', ['id' => $pool->id]);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        $windows->create([
            'pool_id' => $pool->id,
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
            'capacity' => 1,
        ]);
    }

    public function test_inventory_window_updates_keep_provisioned_capacity_consistent(): void
    {
        $pool = InventoryPool::query()->create([
            'placement_id' => (string) \Illuminate\Support\Str::uuid7(),
            'unit_code' => 'spot',
            'capacity_model' => 'quantity',
        ]);
        $window = InventoryWindow::query()->create([
            'pool_id' => $pool->id,
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
            'capacity' => 3,
        ]);

        $keys = app(EnsureCapacityPool::class)->handle($window);
        $service = app(ScopedCapacityReservationServiceInterface::class);
        $writer = app(WriteInventoryWindows::class);
        $service->reserve('window-write-test', [new ScopedCapacityLine($keys['resource_key'], $keys['scope_key'], 2)], 600);

        $writer->update($window, ['capacity' => 5]);
        $this->assertSame(3, $service->available($keys['resource_key'], $keys['scope_key']));

        foreach ([
            fn () => $writer->upsert(['id' => $window->id], ['capacity' => 1]),
            fn () => $writer->update($window, ['ends_at' => now()->addMonths(2)]),
            fn () => $writer->delete($window),
        ] as $mutation) {
            try {
                $mutation();
                $this->fail('Provisioned capacity must not be invalidated.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('cannot be', $exception->getMessage());
            }

            $this->assertDatabaseHas('inventory_windows', ['id' => $window->id, 'capacity' => 5]);
            $this->assertSame(3, $service->available($keys['resource_key'], $keys['scope_key']));
        }

        $service->release('window-write-test');
        $writer->upsert(['id' => $window->id], ['capacity' => 1]);
        $this->assertSame(1, $service->available($keys['resource_key'], $keys['scope_key']));
        $this->assertDatabaseHas('inventory_windows', ['id' => $window->id, 'capacity' => 1]);
    }

    public function test_capacity_provisioning_rejects_unavailable_pools_and_fractional_units(): void
    {
        $pool = InventoryPool::query()->create([
            'placement_id' => (string) \Illuminate\Support\Str::uuid7(),
            'unit_code' => 'spot',
            'capacity_model' => 'quantity',
            'supply_status' => 'unavailable',
        ]);
        $window = InventoryWindow::query()->create([
            'pool_id' => $pool->id,
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
            'capacity' => 3,
        ]);

        $capacity = app(ReservesCapacity::class);
        $service = app(ScopedCapacityReservationServiceInterface::class);

        try {
            $capacity->poolForWindow($window->id);
            $this->fail('An unavailable pool must not accept new reservations.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Inventory pool is not available for new reservations.', $exception->getMessage());
        }

        $this->assertNull($service->available('placement:'.$pool->placement_id, 'window:'.$window->id));
        app(WriteInventoryPools::class)->update($pool, ['supply_status' => 'available']);

        $writer = app(WriteInventoryWindows::class);
        foreach ([-1, 1.5] as $units) {
            try {
                $writer->update($window, ['capacity' => $units]);
                $this->fail('Capacity must not be silently truncated.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Inventory capacity must be a nonnegative whole number.', $exception->getMessage());
            }

            $this->assertDatabaseHas('inventory_windows', ['id' => $window->id, 'capacity' => 3]);
        }

        $keys = $capacity->poolForWindow($window->id);
        $this->assertSame(3, $service->available($keys['resource_key'], $keys['scope_key']));

        app(WriteInventoryPools::class)->update($pool, ['supply_status' => 'unavailable']);
        $this->assertSame(3, $service->available($keys['resource_key'], $keys['scope_key']));
        $this->expectExceptionMessage('Inventory pool is not available for new reservations.');
        $capacity->poolForWindow($window->id);
    }

    public function test_capacity_lookup_rejects_malformed_window_ids_without_queries(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            app(ReservesCapacity::class)->poolForWindow('invalid');
            $this->fail('Malformed window identifier must be rejected.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Inventory window invalid was not found.', $exception->getMessage());
            $this->assertSame([], DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_capacity_lookup_rejects_closed_and_invalid_windows(): void
    {
        $pool = InventoryPool::query()->create([
            'placement_id' => (string) \Illuminate\Support\Str::uuid7(),
            'unit_code' => 'spot',
            'capacity_model' => 'quantity',
        ]);
        $capacity = app(ReservesCapacity::class);
        $service = app(ScopedCapacityReservationServiceInterface::class);

        foreach ([
            ['status' => 'closed'],
            ['closed_at' => now()],
            ['starts_at' => now()->subDays(2), 'ends_at' => now()->subDay()],
            ['starts_at' => now()->addDays(2), 'ends_at' => now()->addDay()],
        ] as $attributes) {
            $window = InventoryWindow::query()->create($attributes + [
                'pool_id' => $pool->id,
                'starts_at' => now(),
                'ends_at' => now()->addMonth(),
                'capacity' => 2,
                'status' => 'open',
            ]);

            try {
                $capacity->poolForWindow($window->id);
                $this->fail('Unavailable inventory windows must not be provisioned.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Inventory window is not available for new reservations.', $exception->getMessage());
            }

            $this->assertNull($service->available('placement:'.$pool->placement_id, 'window:'.$window->id));
        }

        $future = InventoryWindow::query()->create([
            'pool_id' => $pool->id,
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addMonth(),
            'capacity' => 2,
            'status' => 'open',
        ]);
        $keys = $capacity->poolForWindow($future->id);
        $this->assertSame(2, $service->available($keys['resource_key'], $keys['scope_key']));
    }

    public function test_capacity_provisioning_rejects_orphaned_windows(): void
    {
        $window = InventoryWindow::query()->create([
            'pool_id' => (string) \Illuminate\Support\Str::uuid(),
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
            'capacity' => 1,
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The inventory window has no associated placement.');

        app(EnsureCapacityPool::class)->handle($window);
    }

    public function test_inventory_window_maps_to_a_reservable_capacity_pool(): void
    {
        $property = MediaProperty::query()->create([
            'property_type' => 'channel',
            'name' => 'Capacity test property',
            'slug' => 'capacity-test-property',
            'status' => 'active',
        ]);

        $placement = Placement::query()->create([
            'media_property_id' => $property->id,
            'placement_code' => 'capacity-test',
            'name' => 'Capacity test placement',
            'placement_type' => 'Outdoor',
            'status' => 'active',
        ]);

        $pool = InventoryPool::query()->create([
            'placement_id' => $placement->id,
            'unit_code' => 'month',
            'capacity_model' => 'exclusive',
            'base_capacity' => 2,
            'supply_status' => 'available',
        ]);

        $window = InventoryWindow::query()->create([
            'pool_id' => $pool->id,
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
            'capacity' => 2,
            'reserved_quantity' => 0,
            'status' => 'open',
        ]);

        $capacity = app(EnsureCapacityPool::class);
        $capacity->handle($window);

        $service = app(ScopedCapacityReservationServiceInterface::class);
        $line = new ScopedCapacityLine(
            $capacity->resourceKey($window),
            $capacity->scopeKey($window),
            1,
        );

        $this->assertSame(2, $service->available($line->resourceKey, $line->scopeKey));

        $service->reserve('capacity-test-hold', [$line], 600);
        $this->assertSame(1, $service->available($line->resourceKey, $line->scopeKey));

        $service->release('capacity-test-hold');
        $this->assertSame(2, $service->available($line->resourceKey, $line->scopeKey));

        $order = app(CreateOrder::class)->execute(
            orderData: ['currency' => 'MYR', 'subtotal' => 100, 'grand_total' => 100],
            items: [['name' => 'Capacity test', 'quantity' => 1, 'unit_price' => 100]],
        );
        $service->reserve('order:'.$order->order_number, [$line], 600);
        $this->assertSame(1, $service->available($line->resourceKey, $line->scopeKey));

        event(new OrderCanceled(new Order(['order_number' => $order->order_number]), 'invalid cancellation'));
        $this->assertSame(1, $service->available($line->resourceKey, $line->scopeKey));

        app(OrderFulfillment::class)->cancel((string) $order->id, 'test cancellation');
        $this->assertSame(2, $service->available($line->resourceKey, $line->scopeKey));
    }
}

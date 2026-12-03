<?php

namespace Tests\Feature;

use AIArmada\Inventory\Contracts\ScopedCapacityReservationServiceInterface;
use AIArmada\Inventory\Data\ScopedCapacityLine;
use AIArmada\Orders\Contracts\OrderFulfillment;
use AIArmada\Orders\Features\Payments\Actions\RegisterOrderPayment;
use AIArmada\Orders\Models\Order;
use AIArmada\Pricing\Models\Price;
use AIArmada\Pricing\Models\PriceList;
use App\Features\Catalog\Models\MediaProperty;
use App\Features\Catalog\Models\Placement;
use App\Features\Identity\Api\AuthorizesActors;
use App\Features\Identity\Models\Party;
use App\Features\Identity\Models\PartyRole;
use App\Features\Inventory\Actions\EnsureCapacityPool;
use App\Features\Inventory\Api\ReservesCapacity;
use App\Features\Inventory\Models\InventoryPool;
use App\Features\Inventory\Models\InventoryWindow;
use App\Features\Sales\Actions\AcceptQuote;
use App\Features\Sales\Actions\RecordOrderPayment;
use App\Features\Sales\Models\Booking;
use App\Features\Sales\Models\Quote;
use App\Features\Sales\Models\QuoteLine;
use App\Features\Sales\Persistence\WriteBookingLines;
use App\Features\Sales\Persistence\WriteBookings;
use App\Features\Sales\Persistence\WriteQuoteLines;
use App\Features\Sales\Persistence\WriteQuotes;
use Database\Seeders\TaxSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesMediaOffers;
use Tests\TestCase;

class OrderFlowTest extends TestCase
{
    use CreatesMediaOffers;
    use RefreshDatabase;

    public function test_sales_roles_require_an_active_party_and_current_validity(): void
    {
        $actors = app(AuthorizesActors::class);
        $party = Party::factory()->create(['status' => 'active']);
        $role = PartyRole::query()->create([
            'party_id' => $party->id,
            'role_code' => 'seller',
            'valid_from' => now()->subDays(2)->toDateString(),
            'valid_to' => now()->subDay()->toDateString(),
        ]);

        foreach ([
            ['valid_from' => now()->subDays(2)->toDateString(), 'valid_to' => now()->subDay()->toDateString()],
            ['valid_from' => now()->addDay()->toDateString(), 'valid_to' => null],
        ] as $dates) {
            $role->update($dates);

            try {
                $actors->assertCanManageSales($party->id);
                $this->fail('A role outside its validity period must not authorize sales.');
            } catch (AuthorizationException $exception) {
                $this->assertSame('This actor is not permitted to manage sales.', $exception->getMessage());
            }
        }

        $role->update(['valid_from' => now()->toDateString(), 'valid_to' => now()->toDateString()]);
        $actors->assertCanManageSales($party->id);

        $party->update(['status' => 'inactive']);

        foreach ([$party->id, 'invalid'] as $id) {
            try {
                $actors->assertCanManageSales($id);
                $this->fail('An inactive or malformed actor must not authorize sales.');
            } catch (AuthorizationException $exception) {
                $this->assertSame('This actor is not permitted to manage sales.', $exception->getMessage());
            }
        }
    }

    public function test_an_accepted_quote_becomes_one_order_and_a_booking(): void
    {
        $this->seed(TaxSeeder::class);

        $seller = Party::query()->create([
            'party_type' => 'organization',
            'display_name' => 'RA Media Relations Sdn Bhd',
            'slug' => 'ra-media-relations',
            'status' => 'active',
        ]);

        PartyRole::query()->create([
            'party_id' => $seller->id,
            'role_code' => 'seller',
            'valid_from' => now()->toDateString(),
        ]);

        $buyer = Party::query()->create([
            'party_type' => 'organization',
            'display_name' => 'Test Buyer',
            'slug' => 'test-buyer',
            'status' => 'active',
        ]);

        $property = MediaProperty::query()->create([
            'property_type' => 'channel',
            'name' => 'Order test property',
            'slug' => 'order-test-property',
            'status' => 'active',
        ]);

        $placement = Placement::query()->create([
            'media_property_id' => $property->id,
            'placement_code' => 'order-test',
            'name' => 'Order test placement',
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

        $product = $this->createMediaOffer([
            'name' => 'Order Test Billboard',
            'slug' => 'order-test-billboard',
        ], [
            'medium' => 'Outdoor',
            'pricing_mode' => 'fixed',
            'price_from' => 1500,
            'placement_id' => $placement->id,
            'inventory_window_id' => $window->id,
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

        $quote = Quote::query()->create([
            'seller_party_id' => $seller->id,
            'buyer_party_id' => $buyer->id,
            'quote_number' => 'DM-ORDER-TEST',
            'currency_code' => 'MYR',
            'status' => 'requested',
            'price_visibility' => 'private',
            'valid_until' => now()->addDays(14)->toDateString(),
            'subtotal_amount' => 1500,
        ]);

        foreach (range(1, 2) as $index) {
            QuoteLine::query()->create([
                'quote_id' => $quote->id,
                'product_id' => $product->id,
                'kind' => 'media',
                'description' => $product->name.' '.$index,
                'quantity' => 1,
                'unit_price' => 750,
                'line_total' => 750,
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $order = app(AcceptQuote::class)->execute($quote->id, $seller->id);
            $inserts = array_filter(DB::getQueryLog(), fn (array $query): bool => str_starts_with(strtolower($query['query']), 'insert into') && str_contains($query['query'], 'booking_lines'));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertCount(1, $inserts);

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(12000, $order->tax_total);
        $this->assertSame(162000, $order->grand_total);
        $this->assertSame($order->id, $quote->fresh()->order_id);
        $this->assertSame('accepted', $quote->fresh()->status);
        $this->assertSame(1, Booking::query()->count());
        $this->assertSame(2, $order->items()->count());
        $this->assertSame(2, Booking::query()->firstOrFail()->lines()->count());

        $capacity = app(EnsureCapacityPool::class);
        $this->assertSame(0, app(ScopedCapacityReservationServiceInterface::class)
            ->available($capacity->resourceKey($window), $capacity->scopeKey($window)));

        $same = app(AcceptQuote::class)->execute($quote->id, $seller->id);
        $this->assertSame($order->id, $same->id);
        $this->assertSame(1, Order::query()->count());

        $competingQuote = Quote::factory()->create(['seller_party_id' => $seller->id]);
        QuoteLine::factory()->create([
            'quote_id' => $competingQuote->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 750,
        ]);

        try {
            app(AcceptQuote::class)->execute($competingQuote->id, $seller->id);
            $this->fail('An exhausted inventory window must not accept another quote.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Insufficient scoped resource capacity.', $exception->getMessage());
        }

        $this->assertNull($competingQuote->fresh()->order_id);
        $this->assertSame('requested', $competingQuote->fresh()->status);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('bookings', 1);
        $this->assertDatabaseCount('booking_lines', 2);

        $payments = app(RecordOrderPayment::class);
        $payments->execute($order, 62000, 'manual', 'PARTIAL-PAYMENT');
        $this->assertSame(62000, $order->fresh()->getTotalPaid());
        $this->assertSame('held', app(ScopedCapacityReservationServiceInterface::class)
            ->find('order:'.$order->order_number)->state);

        $capacityService = app(ReservesCapacity::class);
        $failingCapacity = \Mockery::mock(ReservesCapacity::class);
        $failingCapacity->shouldReceive('commit')
            ->once()
            ->with('order:'.$order->order_number, (string) $order->id)
            ->andThrow(new \RuntimeException('Capacity commit failed.'));
        $this->app->instance(ReservesCapacity::class, $failingCapacity);

        try {
            app(RecordOrderPayment::class)->execute($order, 100000, 'manual', 'TEST-PAYMENT');
            $this->fail('A failed capacity commit must roll back the settling payment.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Capacity commit failed.', $exception->getMessage());
        } finally {
            $this->app->instance(ReservesCapacity::class, $capacityService);
        }

        $this->assertSame(62000, $order->fresh()->getTotalPaid());
        $this->assertSame(1, $order->payments()->count());

        app(RegisterOrderPayment::class)->execute($order->fresh(), 'TEST-PAYMENT', 'manual', 100000);
        $payments->execute($order->fresh(), 100000, 'manual', 'TEST-PAYMENT');

        $this->assertSame(2, $order->payments()->count());
        $this->assertSame(162000, $order->fresh()->getTotalPaid());
        $this->assertSame('committed', app(ScopedCapacityReservationServiceInterface::class)
            ->find('order:'.$order->order_number)->state);
    }

    public function test_quote_acceptance_rejects_mismatched_inventory_placements(): void
    {
        $this->seed(TaxSeeder::class);
        $seller = Party::factory()->create(['status' => 'active']);
        PartyRole::query()->create(['party_id' => $seller->id, 'role_code' => 'seller']);
        $property = MediaProperty::query()->create([
            'property_type' => 'channel',
            'name' => 'Placement isolation',
            'slug' => 'placement-isolation',
            'status' => 'active',
        ]);
        $placements = [];

        foreach (['expected', 'other'] as $name) {
            $placements[$name] = Placement::query()->create([
                'media_property_id' => $property->id,
                'placement_code' => $name,
                'name' => $name,
                'placement_type' => 'Outdoor',
                'status' => 'active',
            ]);
        }

        $pool = InventoryPool::query()->create([
            'placement_id' => $placements['expected']->id,
            'unit_code' => 'spot',
            'capacity_model' => 'quantity',
        ]);
        $window = InventoryWindow::query()->create([
            'pool_id' => $pool->id,
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
            'capacity' => 3,
        ]);

        foreach ([$placements['other']->id, null] as $placementId) {
            $product = $this->createMediaOffer([], [
                'placement_id' => $placementId,
                'inventory_window_id' => $window->id,
            ]);
            $quote = Quote::factory()->create(['seller_party_id' => $seller->id]);
            QuoteLine::factory()->create(['quote_id' => $quote->id, 'product_id' => $product->id, 'unit_price' => 100]);

            try {
                app(AcceptQuote::class)->execute($quote->id, $seller->id);
                $this->fail('A quote must reserve capacity for the quoted placement.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Quoted placements must match their inventory windows.', $exception->getMessage());
            }

            $this->assertNull($quote->fresh()->order_id);
        }

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('bookings', 0);
        $this->assertNull(app(ScopedCapacityReservationServiceInterface::class)->available('placement:'.$placements['expected']->id, 'window:'.$window->id));
    }

    public function test_invalid_quote_quantities_and_empty_quotes_cannot_create_orders(): void
    {
        $seller = Party::factory()->create(['status' => 'active']);
        PartyRole::query()->create([
            'party_id' => $seller->id,
            'role_code' => 'seller',
            'valid_from' => now()->toDateString(),
        ]);

        foreach ([null, 0, -1, 1.5] as $quantity) {
            $quote = Quote::factory()->create(['seller_party_id' => $seller->id]);

            if ($quantity !== null) {
                QuoteLine::factory()->create([
                    'quote_id' => $quote->id,
                    'quantity' => $quantity,
                    'unit_price' => 100,
                ]);
            }

            try {
                app(AcceptQuote::class)->execute($quote->id, $seller->id);
                $this->fail('Invalid quote must not create an order.');
            } catch (\RuntimeException $exception) {
                $this->assertSame(
                    $quantity === null ? 'An empty quote cannot be accepted.' : 'Quote quantities must be positive whole numbers.',
                    $exception->getMessage(),
                );
            }

            $this->assertNull($quote->fresh()->order_id);
            $this->assertSame('requested', $quote->fresh()->status);
        }

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_ordered_quotes_reject_stale_administrative_edits(): void
    {
        $this->seed(TaxSeeder::class);
        $seller = Party::factory()->create(['status' => 'active']);
        PartyRole::query()->create(['party_id' => $seller->id, 'role_code' => 'seller']);
        $quote = Quote::factory()->create(['seller_party_id' => $seller->id]);
        $line = QuoteLine::factory()->create(['quote_id' => $quote->id, 'unit_price' => 100, 'line_total' => 100]);
        $order = app(AcceptQuote::class)->execute($quote->id, $seller->id);

        foreach ([
            fn () => app(WriteQuotes::class)->update($quote, ['status' => 'draft']),
            fn () => app(WriteQuotes::class)->upsert(['id' => $quote->id], ['status' => 'draft']),
            fn () => app(WriteQuotes::class)->delete($quote),
            fn () => app(WriteQuoteLines::class)->update($line, ['unit_price' => 1]),
            fn () => app(WriteQuoteLines::class)->upsert(['id' => $line->id], ['unit_price' => 1]),
            fn () => app(WriteQuoteLines::class)->create(['quote_id' => $quote->id, 'description' => 'Late line']),
            fn () => app(WriteQuoteLines::class)->delete($line),
        ] as $mutation) {
            try {
                $mutation();
                $this->fail('An ordered quote must not be changed.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('An ordered quote cannot be edited.', $exception->getMessage());
            }
        }

        $this->assertDatabaseHas('quotes', ['id' => $quote->id, 'order_id' => $order->id, 'status' => 'accepted']);
        $this->assertDatabaseHas('quote_lines', ['id' => $line->id, 'unit_price' => 100]);
        $this->assertDatabaseCount('quote_lines', 1);
    }

    public function test_order_linked_bookings_protect_financial_and_capacity_details(): void
    {
        $this->seed(TaxSeeder::class);
        $seller = Party::factory()->create(['status' => 'active']);
        PartyRole::query()->create(['party_id' => $seller->id, 'role_code' => 'seller']);
        $quote = Quote::factory()->create(['seller_party_id' => $seller->id]);
        QuoteLine::factory()->create(['quote_id' => $quote->id, 'unit_price' => 100, 'line_total' => 100]);
        $order = app(AcceptQuote::class)->execute($quote->id, $seller->id);
        $booking = Booking::query()->where('order_id', $order->id)->firstOrFail();
        $line = $booking->lines()->firstOrFail();

        $mutations = [
            fn () => app(WriteBookings::class)->update($booking, ['net_amount' => 1]),
            fn () => app(WriteBookings::class)->update($booking, ['order_id' => null]),
            fn () => app(WriteBookings::class)->upsert(['id' => $booking->id], ['currency_code' => 'USD']),
            fn () => app(WriteBookings::class)->create(['order_id' => $order->id]),
            fn () => app(WriteBookings::class)->delete($booking),
            fn () => app(WriteBookingLines::class)->update($line, ['quantity' => 2]),
            fn () => app(WriteBookingLines::class)->upsert(['id' => $line->id], ['unit_price' => 1]),
            fn () => app(WriteBookingLines::class)->create(['booking_id' => $booking->id]),
            fn () => app(WriteBookingLines::class)->delete($line),
        ];

        foreach ($mutations as $mutation) {
            try {
                $mutation();
                $this->fail('Order-linked booking details must not be changed.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('booking', strtolower($exception->getMessage()));
            }
        }

        $this->assertDatabaseCount('bookings', 1);
        $this->assertDatabaseCount('booking_lines', 1);
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'order_id' => $order->id, 'currency_code' => 'MYR', 'net_amount' => 100]);
        $this->assertDatabaseHas('booking_lines', ['id' => $line->id, 'quantity' => 1, 'unit_price' => 100]);
        $updated = app(WriteBookings::class)->update($booking, ['status' => 'confirmed']);
        $this->assertSame('confirmed', $updated->status);
    }

    public function test_quote_acceptance_rejects_unsupported_currencies_before_order_creation(): void
    {
        $seller = Party::factory()->create(['status' => 'active']);
        PartyRole::query()->create([
            'party_id' => $seller->id,
            'role_code' => 'seller',
            'valid_from' => now()->toDateString(),
        ]);

        foreach (['JPY', 'KWD', 'USD', ''] as $currency) {
            $quote = Quote::factory()->create(['seller_party_id' => $seller->id, 'currency_code' => $currency]);
            QuoteLine::factory()->create(['quote_id' => $quote->id, 'unit_price' => 100]);

            try {
                app(AcceptQuote::class)->execute($quote->id, $seller->id);
                $this->fail('A non-MYR quote must not be processed using MYR pricing and tax.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Only MYR quotes can be accepted.', $exception->getMessage());
            }

            $this->assertNull($quote->fresh()->order_id);
        }

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_quote_acceptance_rejects_values_outside_persistence_ranges(): void
    {
        $seller = Party::factory()->create(['status' => 'active']);
        PartyRole::query()->create([
            'party_id' => $seller->id,
            'role_code' => 'seller',
            'valid_from' => now()->toDateString(),
        ]);

        foreach ([
            ['quantity' => 2147483648, 'unit_price' => 1, 'message' => 'Quote quantity exceeds the supported integer range.'],
            ['quantity' => 1000, 'unit_price' => '10000000000000.00', 'message' => 'Quote subtotal exceeds the supported integer range.'],
        ] as $case) {
            $quote = Quote::factory()->create(['seller_party_id' => $seller->id]);
            QuoteLine::factory()->create([
                'quote_id' => $quote->id,
                'quantity' => $case['quantity'],
                'unit_price' => $case['unit_price'],
            ]);

            try {
                app(AcceptQuote::class)->execute($quote->id, $seller->id);
                $this->fail('Out-of-range quote must not create an order.');
            } catch (\RuntimeException $exception) {
                $this->assertSame($case['message'], $exception->getMessage());
            }

            $this->assertNull($quote->fresh()->order_id);
        }

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_quote_acceptance_rejects_negative_prices_and_missing_products(): void
    {
        $seller = Party::factory()->create(['status' => 'active']);
        PartyRole::query()->create([
            'party_id' => $seller->id,
            'role_code' => 'seller',
            'valid_from' => now()->toDateString(),
        ]);

        foreach ([
            ['attributes' => ['unit_price' => -10], 'message' => 'Quote line prices cannot be negative.'],
            ['attributes' => ['product_id' => (string) \Illuminate\Support\Str::uuid7()], 'message' => 'A quoted product no longer exists.'],
        ] as $case) {
            $quote = Quote::factory()->create(['seller_party_id' => $seller->id]);
            QuoteLine::factory()->create(['quote_id' => $quote->id] + $case['attributes']);

            try {
                app(AcceptQuote::class)->execute($quote->id, $seller->id);
                $this->fail('Invalid quote must not create an order.');
            } catch (\RuntimeException $exception) {
                $this->assertSame($case['message'], $exception->getMessage());
            }

            $this->assertNull($quote->fresh()->order_id);
        }

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_settlement_requires_a_reservation_for_inventory_backed_booking_lines(): void
    {
        $this->seed(TaxSeeder::class);
        $seller = Party::factory()->create(['status' => 'active']);
        PartyRole::query()->create(['party_id' => $seller->id, 'role_code' => 'seller']);
        $quote = Quote::factory()->create(['seller_party_id' => $seller->id]);
        QuoteLine::factory()->create(['quote_id' => $quote->id, 'unit_price' => 100, 'line_total' => 100]);
        $order = app(AcceptQuote::class)->execute($quote->id, $seller->id);

        $booking = Booking::query()->where('order_id', $order->id)->firstOrFail();
        $booking->lines()->firstOrFail()->update(['inventory_window_id' => (string) \Illuminate\Support\Str::uuid7()]);

        try {
            app(RegisterOrderPayment::class)->execute($order, 'MISSING-HOLD', 'manual', $order->grand_total);
            $this->fail('A capacity-backed booking cannot settle without a reservation.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Capacity reservation reference not found.', $exception->getMessage());
        }

        $this->assertSame(0, $order->fresh()->getTotalPaid());
        $this->assertSame(0, $order->payments()->count());
    }

    public function test_settling_payment_rejects_an_expired_capacity_hold(): void
    {
        $this->seed(TaxSeeder::class);

        $seller = Party::factory()->create(['status' => 'active']);
        PartyRole::query()->create([
            'party_id' => $seller->id,
            'role_code' => 'seller',
            'valid_from' => now()->toDateString(),
        ]);

        $quote = Quote::factory()->create(['seller_party_id' => $seller->id]);
        QuoteLine::factory()->create([
            'quote_id' => $quote->id,
            'unit_price' => 100,
            'line_total' => 100,
        ]);

        $order = app(AcceptQuote::class)->execute($quote->id, $seller->id);
        $service = app(ScopedCapacityReservationServiceInterface::class);
        $reference = 'order:'.$order->order_number;
        $service->setCapacity('placement:expiry-test', 'window:expiry-test', 1);
        $service->reserve($reference, [new ScopedCapacityLine('placement:expiry-test', 'window:expiry-test', 1)], 60);

        $this->travel(61)->seconds();

        try {
            app(RegisterOrderPayment::class)->execute($order, 'EXPIRED-HOLD', 'manual', $order->grand_total);
            $this->fail('An expired hold must not be silently ignored.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Order capacity is no longer available for commitment.', $exception->getMessage());
        }

        $this->assertSame(0, $order->fresh()->getTotalPaid());
        $this->assertSame(0, $order->payments()->count());
        $this->assertSame('expired', $service->find($reference)->state);
        $this->assertSame(1, $service->available('placement:expiry-test', 'window:expiry-test'));
        $this->travelBack();
    }

    public function test_cancelling_an_uncommitted_order_releases_the_held_capacity(): void
    {
        $this->seed(TaxSeeder::class);

        $seller = Party::query()->create([
            'party_type' => 'organization',
            'display_name' => 'RA Media Relations Sdn Bhd',
            'slug' => 'ra-media-relations',
            'status' => 'active',
        ]);

        PartyRole::query()->create([
            'party_id' => $seller->id,
            'role_code' => 'seller',
            'valid_from' => now()->toDateString(),
        ]);

        $buyer = Party::query()->create([
            'party_type' => 'organization',
            'display_name' => 'Cancel Buyer',
            'slug' => 'cancel-buyer',
            'status' => 'active',
        ]);

        $property = MediaProperty::query()->create([
            'property_type' => 'channel',
            'name' => 'Cancel property',
            'slug' => 'cancel-property',
            'status' => 'active',
        ]);

        $placement = Placement::query()->create([
            'media_property_id' => $property->id,
            'placement_code' => 'cancel-placement',
            'name' => 'Cancel placement',
            'placement_type' => 'Outdoor',
            'status' => 'active',
        ]);

        $pool = InventoryPool::query()->create([
            'placement_id' => $placement->id,
            'unit_code' => 'month',
            'capacity_model' => 'exclusive',
            'base_capacity' => 1,
            'supply_status' => 'available',
        ]);

        $window = InventoryWindow::query()->create([
            'pool_id' => $pool->id,
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
            'capacity' => 1,
            'reserved_quantity' => 0,
            'status' => 'open',
        ]);

        $product = $this->createMediaOffer([
            'name' => 'Cancel Billboard',
            'slug' => 'cancel-billboard',
        ], [
            'medium' => 'Outdoor',
            'pricing_mode' => 'fixed',
            'price_from' => 1500,
            'placement_id' => $placement->id,
            'inventory_window_id' => $window->id,
        ]);

        $quote = Quote::query()->create([
            'seller_party_id' => $seller->id,
            'buyer_party_id' => $buyer->id,
            'quote_number' => 'DM-CANCEL-TEST',
            'currency_code' => 'MYR',
            'status' => 'requested',
            'price_visibility' => 'private',
            'valid_until' => now()->addDays(14)->toDateString(),
            'subtotal_amount' => 1500,
        ]);

        QuoteLine::query()->create([
            'quote_id' => $quote->id,
            'product_id' => $product->id,
            'kind' => 'media',
            'description' => $product->name,
            'quantity' => 1,
            'unit_price' => 1500,
            'line_total' => 1500,
        ]);

        $order = app(AcceptQuote::class)->execute($quote->id, $seller->id);

        $this->assertSame('held', app(ScopedCapacityReservationServiceInterface::class)
            ->find('order:'.$order->order_number)->state);

        app(OrderFulfillment::class)->cancel((string) $order->id, 'Customer withdrew', $seller->id);

        $this->assertSame('released', app(ScopedCapacityReservationServiceInterface::class)
            ->find('order:'.$order->order_number)->state);

        $booking = Booking::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame('cancelled', $booking->status);
        $this->assertNotNull($booking->cancelled_at);
        $cancelledAt = $booking->cancelled_at->toIso8601String();

        $this->travel(1)->minutes();
        app(WriteBookings::class)->cancelForOrder((string) $order->id);
        $this->assertSame($cancelledAt, $booking->fresh()->cancelled_at->toIso8601String());
        $this->travelBack();

        try {
            app(WriteBookings::class)->update($booking, ['status' => 'pending']);
            $this->fail('A cancelled order-linked booking cannot be reopened.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('A cancelled order-linked booking cannot be reopened.', $exception->getMessage());
        }
    }
}

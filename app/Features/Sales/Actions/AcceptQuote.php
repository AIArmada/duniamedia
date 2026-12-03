<?php

declare(strict_types=1);

namespace App\Features\Sales\Actions;

use AIArmada\CommerceSupport\Support\MoneyNormalizer;
use AIArmada\Orders\Features\Lifecycle\Actions\CreateOrder;
use AIArmada\Orders\Models\Order;
use AIArmada\Tax\Contracts\TaxCalculatorInterface;
use App\Features\Catalog\Api\ResolvesMediaProfiles;
use App\Features\Identity\Api\AuthorizesActors;
use App\Features\Inventory\Api\ReservesCapacity;
use App\Features\Sales\Models\Booking;
use App\Features\Sales\Models\BookingLine;
use App\Features\Sales\Models\Quote;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class AcceptQuote
{
    public function __construct(
        private AuthorizesActors $actors,
        private ResolvesMediaProfiles $mediaProfiles,
        private CreateOrder $orders,
        private TaxCalculatorInterface $tax,
        private ReservesCapacity $capacity,
    ) {}

    public function execute(string $quoteId, string $actorPartyId): Order
    {
        $this->actors->assertCanManageSales($actorPartyId);

        return DB::transaction(function () use ($quoteId): Order {
            $quote = Quote::query()->whereKey($quoteId)->lockForUpdate()->firstOrFail();

            if ($quote->order_id !== null) {
                return Order::query()->findOrFail($quote->order_id);
            }

            if (in_array($quote->status, ['declined', 'expired'], true) || $quote->isExpired()) {
                throw new RuntimeException('This quote can no longer be accepted.');
            }

            if ($quote->currency_code !== 'MYR') {
                throw new RuntimeException('Only MYR quotes can be accepted.');
            }

            $quote->loadMissing('lines.product');

            if ($quote->lines->isEmpty()) {
                throw new RuntimeException('An empty quote cannot be accepted.');
            }

            $productIds = $quote->lines->pluck('product_id')->filter()->unique()->values()->all();
            $profiles = $this->mediaProfiles->bookingDetailsByProductIds(...$productIds);

            $items = [];
            $subtotal = 0;

            foreach ($quote->lines as $line) {
                $quantity = (int) $line->quantity;

                if ($quantity < 1 || (string) $line->quantity !== $quantity.'.000') {
                    throw new RuntimeException('Quote quantities must be positive whole numbers.');
                }

                if ($quantity > 2147483647) {
                    throw new RuntimeException('Quote quantity exceeds the supported integer range.');
                }

                $unitPrice = MoneyNormalizer::fromDecimal((string) $line->unit_price);

                if ($unitPrice < 0) {
                    throw new RuntimeException('Quote line prices cannot be negative.');
                }

                if ($line->product_id !== null && $line->product === null) {
                    throw new RuntimeException('A quoted product no longer exists.');
                }

                if ($unitPrice > intdiv(999999999999999999 - $subtotal, $quantity)) {
                    throw new RuntimeException('Quote subtotal exceeds the supported integer range.');
                }

                $subtotal += $unitPrice * $quantity;

                $items[] = [
                    'name' => $line->description,
                    'sku' => $line->product?->sku,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'purchasable_id' => $line->product_id,
                    'purchasable_type' => $line->product?->getMorphClass(),
                    'metadata' => ['quote_line_id' => $line->id],
                ];
            }

            $tax = $this->tax->calculateTax($subtotal, 'sst-8')->taxAmount;

            if ($tax > PHP_INT_MAX - $subtotal) {
                throw new RuntimeException('Quote total exceeds the supported integer range.');
            }

            $order = $this->orders->execute(
                orderData: [
                    'currency' => $quote->currency_code,
                    'subtotal' => $subtotal,
                    'tax_total' => $tax,
                    'grand_total' => $subtotal + $tax,
                    'notes' => $quote->notes,
                    'metadata' => [
                        'quote_id' => $quote->id,
                        'quote_number' => $quote->quote_number,
                    ],
                ],
                items: $items,
                intakeSource: 'quote',
                intakeId: $quote->quote_number,
            );

            $booking = Booking::query()->create([
                'order_id' => $order->id,
                'quote_id' => $quote->id,
                'buyer_party_id' => $quote->buyer_party_id,
                'seller_party_id' => $quote->seller_party_id,
                'booking_number' => 'BK-'.$order->order_number,
                'status' => 'pending',
                'currency_code' => $quote->currency_code,
                'booked_at' => now(),
                'net_amount' => MoneyNormalizer::toDecimalString($subtotal),
            ]);

            $records = [];
            $now = now();

            foreach ($quote->lines as $line) {
                $profile = $line->product_id === null ? [] : ($profiles[$line->product_id] ?? []);

                $records[] = [
                    'id' => (string) Str::uuid7(),
                    'booking_id' => $booking->id,
                    'product_id' => $line->product_id,
                    'placement_id' => $profile['placement_id'] ?? null,
                    'inventory_window_id' => $profile['inventory_window_id'] ?? null,
                    'quantity' => $line->quantity,
                    'unit_price' => $line->unit_price,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($records, 500) as $chunk) {
                BookingLine::query()->insert($chunk);
            }

            $this->holdCapacity($order, $quote, $profiles);

            $quote->forceFill([
                'order_id' => $order->id,
                'status' => 'accepted',
                'accepted_at' => now(),
            ])->save();

            return $order;
        });
    }

    /** @param array<string, array{placement_id: ?string, inventory_window_id: ?string}> $profiles */
    private function holdCapacity(Order $order, Quote $quote, array $profiles): void
    {
        $quantities = [];
        $placements = [];

        foreach ($quote->lines as $line) {
            $profile = $line->product_id === null ? [] : ($profiles[$line->product_id] ?? []);
            $windowId = $profile['inventory_window_id'] ?? null;

            if ($windowId === null) {
                continue;
            }

            $placementId = $profile['placement_id'] ?? null;

            if ($placementId === null || (isset($placements[$windowId]) && $placements[$windowId] !== $placementId)) {
                throw new RuntimeException('Quoted placements must match their inventory windows.');
            }

            $placements[$windowId] = $placementId;
            $quantity = (int) $line->quantity;
            $prior = $quantities[$windowId] ?? 0;

            if ($quantity > PHP_INT_MAX - $prior) {
                throw new RuntimeException('Quote capacity demand exceeds the supported integer range.');
            }

            $quantities[$windowId] = $prior + $quantity;
        }

        ksort($quantities, SORT_STRING);
        $lines = [];

        foreach ($quantities as $windowId => $quantity) {
            $pool = $this->capacity->poolForWindow($windowId);

            if ($pool['resource_key'] !== 'placement:'.$placements[$windowId]) {
                throw new RuntimeException('Quoted placements must match their inventory windows.');
            }

            $lines[] = [
                'resource_key' => $pool['resource_key'],
                'scope_key' => $pool['scope_key'],
                'quantity' => $quantity,
            ];
        }

        if ($lines !== []) {
            $this->capacity->reserve('order:'.$order->order_number, $lines, 3600);
        }
    }
}

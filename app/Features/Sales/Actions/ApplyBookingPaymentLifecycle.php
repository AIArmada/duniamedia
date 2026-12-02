<?php

declare(strict_types=1);

namespace App\Features\Sales\Actions;

use AIArmada\Orders\Contracts\OrderPaymentLifecycle;
use AIArmada\Orders\Models\Order;
use App\Features\Inventory\Api\ReservesCapacity;
use App\Features\Sales\Models\Booking;
use App\Features\Sales\Models\BookingLine;

final readonly class ApplyBookingPaymentLifecycle implements OrderPaymentLifecycle
{
    public function __construct(
        private OrderPaymentLifecycle $lifecycle,
        private ReservesCapacity $capacity,
    ) {}

    public function markPaid(string $orderId): void
    {
        (new Order)->getConnection()->transaction(function () use ($orderId): void {
            $this->lifecycle->markPaid($orderId);

            if (! Booking::query()->where('order_id', $orderId)->exists()) {
                return;
            }

            $order = Order::query()->forOwner()->findOrFail($orderId);
            $reference = 'order:'.$order->order_number;

            if (BookingLine::query()->whereIn('booking_id', Booking::query()->where('order_id', $orderId)->select('id'))->whereNotNull('inventory_window_id')->exists()) {
                $this->capacity->commit($reference, $orderId);

                return;
            }

            $this->capacity->commitIfHeld($reference, $orderId);
        });
    }

    public function markRefunded(string $orderId): void
    {
        (new Order)->getConnection()->transaction(function () use ($orderId): void {
            $this->lifecycle->markRefunded($orderId);

            if (! Booking::query()->where('order_id', $orderId)->exists()) {
                return;
            }

            $order = Order::query()->forOwner()->findOrFail($orderId);
            $this->capacity->releaseHold('order:'.$order->order_number);
        });
    }

    public function markPaymentFailed(string $orderId): void
    {
        $this->lifecycle->markPaymentFailed($orderId);
    }
}

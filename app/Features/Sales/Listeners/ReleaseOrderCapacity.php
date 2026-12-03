<?php

declare(strict_types=1);

namespace App\Features\Sales\Listeners;

use AIArmada\Orders\Events\OrderCanceled;
use App\Features\Inventory\Api\ReservesCapacity;
use App\Features\Sales\Persistence\WriteBookings;
use Illuminate\Support\Str;

final readonly class ReleaseOrderCapacity
{
    public function __construct(
        private ReservesCapacity $capacity,
        private WriteBookings $bookings,
    ) {}

    public function handle(OrderCanceled $event): void
    {
        $order = $event->order;
        $orderId = (string) $order->getKey();

        if (! $order->exists || ! Str::isUuid($orderId)) {
            return;
        }

        $order->getConnection()->transaction(function () use ($order, $orderId): void {
            $this->capacity->releaseHold('order:'.$order->order_number);
            $this->bookings->cancelForOrder($orderId);
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Features\Sales\Listeners;

use AIArmada\Orders\Events\OrderCanceled;
use App\Features\Inventory\Api\ReservesCapacity;
use App\Features\Sales\Persistence\WriteBookings;

final readonly class ReleaseOrderCapacity
{
    public function __construct(
        private ReservesCapacity $capacity,
        private WriteBookings $bookings,
    ) {}

    public function handle(OrderCanceled $event): void
    {
        $event->order->getConnection()->transaction(function () use ($event): void {
            $this->capacity->releaseHold('order:'.$event->order->order_number);
            $this->bookings->cancelForOrder((string) $event->order->id);
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Features\Sales\Actions;

use AIArmada\Orders\Features\Payments\Actions\RegisterOrderPayment;
use AIArmada\Orders\Models\Order;
use App\Features\Inventory\Api\ReservesCapacity;
use Illuminate\Support\Str;

final readonly class RecordOrderPayment
{
    public function __construct(
        private RegisterOrderPayment $payments,
        private ReservesCapacity $capacity,
    ) {}

    public function execute(Order $order, int $amount, ?string $gateway = null, ?string $transactionId = null): Order
    {
        return $order->getConnection()->transaction(function () use ($order, $amount, $gateway, $transactionId): Order {
            $paidOrder = $this->payments->execute(
                order: $order,
                transactionId: $transactionId ?: 'MANUAL-'.Str::uuid(),
                gateway: $gateway ?: 'manual',
                amount: $amount,
            );

            if ($paidOrder->isFullyPaid()) {
                $this->capacity->commitIfHeld('order:'.$paidOrder->order_number, (string) $paidOrder->id);
            }

            return $paidOrder;
        });
    }
}

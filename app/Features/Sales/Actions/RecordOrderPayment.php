<?php

declare(strict_types=1);

namespace App\Features\Sales\Actions;

use AIArmada\Orders\Features\Payments\Actions\RegisterOrderPayment;
use AIArmada\Orders\Models\Order;
use Illuminate\Support\Str;

final readonly class RecordOrderPayment
{
    public function __construct(private RegisterOrderPayment $payments) {}

    public function execute(Order $order, int $amount, ?string $gateway = null, ?string $transactionId = null): Order
    {
        return $this->payments->execute(
            order: $order,
            transactionId: $transactionId ?: 'MANUAL-'.Str::uuid(),
            gateway: $gateway ?: 'manual',
            amount: $amount,
        );
    }
}

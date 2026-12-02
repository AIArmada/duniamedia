<?php

declare(strict_types=1);

namespace App\Features\Inventory\Actions;

use AIArmada\Inventory\Contracts\ScopedCapacityReservationServiceInterface;
use App\Features\Inventory\Models\InventoryPool;
use App\Features\Inventory\Models\InventoryWindow;
use RuntimeException;

final readonly class EnsureCapacityPool
{
    public function __construct(private ScopedCapacityReservationServiceInterface $reservations) {}

    /** @return array{resource_key: string, scope_key: string, capacity: int} */
    public function handle(InventoryWindow $window): array
    {
        $resourceKey = $this->resourceKey($window);
        $scopeKey = $this->scopeKey($window);
        $capacity = (int) $window->capacity;

        $this->reservations->setCapacity($resourceKey, $scopeKey, $capacity);

        return [
            'resource_key' => $resourceKey,
            'scope_key' => $scopeKey,
            'capacity' => $capacity,
        ];
    }

    public function resourceKey(InventoryWindow $window): string
    {
        $placementId = InventoryPool::query()->whereKey($window->pool_id)->value('placement_id');

        if ($placementId === null) {
            throw new RuntimeException('The inventory window has no associated placement.');
        }

        return 'placement:'.$placementId;
    }

    public function scopeKey(InventoryWindow $window): string
    {
        return 'window:'.$window->id;
    }
}

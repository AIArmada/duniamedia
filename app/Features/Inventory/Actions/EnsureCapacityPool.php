<?php

declare(strict_types=1);

namespace App\Features\Inventory\Actions;

use AIArmada\Inventory\Contracts\ScopedCapacityReservationServiceInterface;
use App\Features\Inventory\Models\InventoryPool;
use App\Features\Inventory\Models\InventoryWindow;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class EnsureCapacityPool
{
    public function __construct(private ScopedCapacityReservationServiceInterface $reservations) {}

    /** @return array{resource_key: string, scope_key: string, capacity: int} */
    public function handle(InventoryWindow $window): array
    {
        return DB::transaction(function () use ($window): array {
            $pool = InventoryPool::query()->whereKey($window->pool_id)->sharedLock()->first(['id', 'placement_id', 'supply_status']);

            if ($pool === null) {
                throw new RuntimeException('The inventory window has no associated placement.');
            }

            if ($pool->supply_status !== 'available') {
                throw new RuntimeException('Inventory pool is not available for new reservations.');
            }

            $resourceKey = 'placement:'.$pool->placement_id;
            $scopeKey = $this->scopeKey($window);
            $capacity = $this->capacityUnits($window);

            $this->reservations->setCapacity($resourceKey, $scopeKey, $capacity);

            return [
                'resource_key' => $resourceKey,
                'scope_key' => $scopeKey,
                'capacity' => $capacity,
            ];
        });
    }

    public function capacityUnits(InventoryWindow $window): int
    {
        $capacity = (string) $window->capacity;
        $units = (int) $capacity;

        if ($units < 0 || $capacity !== $units.'.000') {
            throw new RuntimeException('Inventory capacity must be a nonnegative whole number.');
        }

        return $units;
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

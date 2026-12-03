<?php

declare(strict_types=1);

namespace App\Features\Inventory\Persistence;

use AIArmada\Inventory\Contracts\ScopedCapacityReservationServiceInterface;
use App\Features\Inventory\Actions\EnsureCapacityPool;
use App\Features\Inventory\Models\InventoryPool;
use App\Features\Inventory\Models\InventoryWindow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class WriteInventoryWindows
{
    public function __construct(
        private EnsureCapacityPool $capacity,
        private ScopedCapacityReservationServiceInterface $reservations,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes): InventoryWindow
    {
        return DB::transaction(function () use ($attributes): InventoryWindow {
            InventoryPool::query()->whereKey($attributes['pool_id'])->lockForUpdate()->firstOrFail();

            $window = new InventoryWindow($attributes);
            $this->capacity->capacityUnits($window);
            $window->save();

            return $window;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Model $record, array $attributes): InventoryWindow
    {
        return $record->getConnection()->transaction(function () use ($record, $attributes): InventoryWindow {
            $window = InventoryWindow::query()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

            return $this->updateLockedWindow($window, $attributes);
        });
    }

    /**
     * @param  array<string, mixed>  $keys
     * @param  array<string, mixed>  $attributes
     */
    public function upsert(array $keys, array $attributes): InventoryWindow
    {
        return DB::transaction(function () use ($keys, $attributes): InventoryWindow {
            $window = InventoryWindow::query()->where($keys)->lockForUpdate()->first();

            return $window === null
                ? $this->create(array_merge($keys, $attributes))
                : $this->updateLockedWindow($window, $attributes);
        });
    }

    public function delete(Model $record): void
    {
        $record->getConnection()->transaction(function () use ($record): void {
            $window = InventoryWindow::query()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

            if ($this->isProvisioned($window)) {
                throw new RuntimeException('A provisioned inventory window cannot be deleted.');
            }

            $window->delete();
        });
    }

    /** @param array<string, mixed> $attributes */
    private function updateLockedWindow(InventoryWindow $window, array $attributes): InventoryWindow
    {
        $original = clone $window;
        $window->fill($attributes);

        if ($window->isDirty(['pool_id', 'capacity', 'starts_at', 'ends_at'])) {
            $units = $this->capacity->capacityUnits($window);
            $resourceKey = $this->capacity->resourceKey($original);
            $scopeKey = $this->capacity->scopeKey($original);

            if ($this->reservations->available($resourceKey, $scopeKey) !== null) {
                if ($window->isDirty(['pool_id', 'starts_at', 'ends_at'])) {
                    throw new RuntimeException('A provisioned inventory window cannot be moved or rescheduled.');
                }

                $this->reservations->setCapacity($resourceKey, $scopeKey, $units);
            }
        }

        if ($window->isDirty('pool_id')) {
            InventoryPool::query()->whereKey($window->pool_id)->lockForUpdate()->firstOrFail();
        }

        $window->save();

        return $window;
    }

    private function isProvisioned(InventoryWindow $window): bool
    {
        return $this->reservations->available(
            $this->capacity->resourceKey($window),
            $this->capacity->scopeKey($window),
        ) !== null;
    }
}

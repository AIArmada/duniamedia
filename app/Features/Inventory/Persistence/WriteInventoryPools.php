<?php

declare(strict_types=1);

namespace App\Features\Inventory\Persistence;

use App\Features\Inventory\Models\InventoryPool;
use App\Features\Inventory\Models\InventoryWindow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class WriteInventoryPools
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes): InventoryPool
    {
        return InventoryPool::query()->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Model $record, array $attributes): InventoryPool
    {
        return $record->getConnection()->transaction(function () use ($record, $attributes): InventoryPool {
            $pool = InventoryPool::query()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

            return $this->updateLockedPool($pool, $attributes);
        });
    }

    /**
     * @param  array<string, mixed>  $keys
     * @param  array<string, mixed>  $attributes
     */
    public function upsert(array $keys, array $attributes): InventoryPool
    {
        return DB::transaction(function () use ($keys, $attributes): InventoryPool {
            $pool = InventoryPool::query()->where($keys)->lockForUpdate()->first();

            return $pool === null
                ? $this->create(array_merge($keys, $attributes))
                : $this->updateLockedPool($pool, $attributes);
        });
    }

    public function delete(Model $record): void
    {
        $record->getConnection()->transaction(function () use ($record): void {
            $pool = InventoryPool::query()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
            $this->assertWithoutWindows($pool);
            $pool->delete();
        });
    }

    /** @param array<string, mixed> $attributes */
    private function updateLockedPool(InventoryPool $pool, array $attributes): InventoryPool
    {
        $pool->fill($attributes);

        if ($pool->isDirty(['placement_id', 'unit_code', 'capacity_model'])) {
            $this->assertWithoutWindows($pool);
        }

        $pool->save();

        return $pool;
    }

    private function assertWithoutWindows(InventoryPool $pool): void
    {
        if (InventoryWindow::query()->where('pool_id', $pool->id)->exists()) {
            throw new RuntimeException('An inventory pool with windows cannot be deleted or reassigned.');
        }
    }
}

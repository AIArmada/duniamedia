<?php

declare(strict_types=1);

namespace App\Features\Inventory\Queries;

use AIArmada\Inventory\Contracts\ScopedCapacityReservationServiceInterface;
use AIArmada\Inventory\Data\ScopedCapacityLine;
use App\Features\Inventory\Actions\EnsureCapacityPool;
use App\Features\Inventory\Api\ReservesCapacity;
use App\Features\Inventory\Models\InventoryWindow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class ReserveCapacity implements ReservesCapacity
{
    public function __construct(
        private EnsureCapacityPool $capacity,
        private ScopedCapacityReservationServiceInterface $reservations,
    ) {}

    /**
     * @return array{resource_key: string, scope_key: string, capacity: int}
     */
    public function poolForWindow(string $inventoryWindowId): array
    {
        if (! Str::isUuid($inventoryWindowId)) {
            throw new RuntimeException("Inventory window {$inventoryWindowId} was not found.");
        }

        return DB::transaction(function () use ($inventoryWindowId): array {
            $window = InventoryWindow::query()->lockForUpdate()->find($inventoryWindowId);

            if ($window === null) {
                throw new RuntimeException("Inventory window {$inventoryWindowId} was not found.");
            }

            if ($window->status !== 'open' || $window->closed_at !== null || $window->ends_at <= now() || $window->ends_at <= $window->starts_at) {
                throw new RuntimeException('Inventory window is not available for new reservations.');
            }

            return $this->capacity->handle($window);
        });
    }

    /**
     * @param  list<array{resource_key: string, scope_key: string, quantity: int}>  $lines
     */
    public function reserve(string $reference, array $lines, int $ttlSeconds): void
    {
        $this->reservations->reserve(
            $reference,
            array_map(
                static fn (array $line): ScopedCapacityLine => new ScopedCapacityLine(
                    $line['resource_key'],
                    $line['scope_key'],
                    $line['quantity'],
                ),
                $lines,
            ),
            $ttlSeconds,
        );
    }

    public function commit(string $reference, string $orderId): void
    {
        $this->reservations->commit($reference, $orderId);
    }

    public function release(string $reference): void
    {
        $this->reservations->release($reference);
    }

    public function releaseHold(string $reference): void
    {
        if ($this->state($reference) === 'held') {
            $this->reservations->release($reference);
        }
    }

    public function commitIfHeld(string $reference, string $orderId): void
    {
        $state = $this->state($reference);

        if ($state === 'not_found') {
            return;
        }

        if (! in_array($state, ['held', 'committed'], true)) {
            throw new RuntimeException('Order capacity is no longer available for commitment.');
        }

        $this->reservations->commit($reference, $orderId);
    }

    public function state(string $reference): string
    {
        return $this->reservations->find($reference)->state;
    }
}

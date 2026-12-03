<?php

declare(strict_types=1);

namespace App\Features\Inventory\Queries;

use App\Features\Inventory\Api\ListsInventoryWindows;
use App\Features\Inventory\Models\InventoryWindow;
use Illuminate\Support\Str;

final readonly class ListInventoryWindows implements ListsInventoryWindows
{
    /** @return array<string, string> */
    public function options(): array
    {
        return InventoryWindow::query()
            ->orderBy('starts_at')
            ->get(['id', 'starts_at', 'ends_at'])
            ->mapWithKeys(fn (InventoryWindow $window): array => [$window->id => $this->label($window)])
            ->all();
    }

    /** @return array<string, string> */
    public function searchOptions(string $search): array
    {
        $like = '%'.trim($search).'%';

        return InventoryWindow::query()
            ->where(fn ($query) => $query->whereRaw('CAST(starts_at AS TEXT) LIKE ?', [$like])->orWhereRaw('CAST(ends_at AS TEXT) LIKE ?', [$like]))
            ->orderBy('starts_at')
            ->orderBy('id')
            ->limit(50)
            ->get(['id', 'starts_at', 'ends_at'])
            ->mapWithKeys(fn (InventoryWindow $window): array => [$window->id => $this->label($window)])
            ->all();
    }

    public function optionLabel(string $id): ?string
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        $window = InventoryWindow::query()->find($id, ['id', 'starts_at', 'ends_at']);

        return $window === null ? null : $this->label($window);
    }

    public function belongsToPlacement(string $windowId, string $placementId): bool
    {
        if (! Str::isUuid($windowId) || ! Str::isUuid($placementId)) {
            return false;
        }

        return InventoryWindow::query()
            ->join('inventory_pools', 'inventory_pools.id', '=', 'inventory_windows.pool_id')
            ->where('inventory_windows.id', $windowId)
            ->where('inventory_pools.placement_id', $placementId)
            ->exists();
    }

    private function label(InventoryWindow $window): string
    {
        return $window->getAttribute('starts_at')->format('Y-m-d').' -> '.$window->getAttribute('ends_at')->format('Y-m-d');
    }
}

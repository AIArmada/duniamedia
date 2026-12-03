<?php

declare(strict_types=1);

namespace App\Features\Inventory\Api;

interface ListsInventoryWindows
{
    /**
     * @return array<string, string> id => human label
     */
    public function options(): array;

    /** @return array<string, string> */
    public function searchOptions(string $search): array;

    public function optionLabel(string $id): ?string;

    public function belongsToPlacement(string $windowId, string $placementId): bool;
}

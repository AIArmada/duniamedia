<?php

declare(strict_types=1);

namespace App\Features\Catalog\Queries;

use App\Features\Catalog\Api\ResolvesMediaProfiles;
use App\Features\Catalog\Models\MediaProfile;

final readonly class ResolveMediaProfiles implements ResolvesMediaProfiles
{
    public function bookingDetailsByProductIds(string ...$productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $details = [];

        foreach (MediaProfile::query()->whereIn('product_id', array_unique($productIds))->get(['product_id', 'placement_id', 'inventory_window_id']) as $profile) {
            $details[$profile->product_id] = [
                'placement_id' => $profile->placement_id,
                'inventory_window_id' => $profile->inventory_window_id,
            ];
        }

        return $details;
    }

    public function placementId(string $productId): ?string
    {
        return $this->column($productId, 'placement_id');
    }

    public function inventoryWindowId(string $productId): ?string
    {
        return $this->column($productId, 'inventory_window_id');
    }

    public function medium(string $productId): ?string
    {
        return $this->column($productId, 'medium');
    }

    private function column(string $productId, string $column): ?string
    {
        $value = MediaProfile::query()->where('product_id', $productId)->value($column);

        return $value === null ? null : (string) $value;
    }
}

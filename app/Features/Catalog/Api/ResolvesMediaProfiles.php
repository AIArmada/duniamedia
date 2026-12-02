<?php

declare(strict_types=1);

namespace App\Features\Catalog\Api;

interface ResolvesMediaProfiles
{
    /** @return array<string, array{placement_id: ?string, inventory_window_id: ?string}> */
    public function bookingDetailsByProductIds(string ...$productIds): array;

    public function placementId(string $productId): ?string;

    public function inventoryWindowId(string $productId): ?string;

    public function medium(string $productId): ?string;
}

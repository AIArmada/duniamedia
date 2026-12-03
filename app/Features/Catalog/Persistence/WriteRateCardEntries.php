<?php

declare(strict_types=1);

namespace App\Features\Catalog\Persistence;

use AIArmada\Products\Models\Product;
use App\Features\Catalog\Models\MediaProfile;
use App\Features\Catalog\Models\RateCardEntry;
use App\Features\Catalog\Models\RateCardSection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class WriteRateCardEntries
{
    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function replaceAll(array $rows): int
    {
        return DB::transaction(function () use ($rows): int {
            RateCardEntry::query()->delete();

            foreach (array_chunk($rows, 500) as $chunk) {
                RateCardEntry::query()->insert($chunk);
            }

            return count($rows);
        });
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function replaceForProduct(Product|string $product, array $rows): int
    {
        $productId = $product instanceof Product ? $product->id : $product;

        foreach ($rows as $row) {
            if (($row['product_id'] ?? null) !== $productId) {
                throw new InvalidArgumentException('Rate-card entries must belong to the product being replaced.');
            }
        }

        return DB::transaction(function () use ($productId, $rows): int {
            $sectionIds = array_values(array_unique(array_filter(array_column($rows, 'section_id'), fn (mixed $id): bool => $id !== null)));
            $profileIds = array_values(array_unique(array_filter(array_column($rows, 'media_profile_id'), fn (mixed $id): bool => $id !== null)));

            foreach (array_merge($sectionIds, $profileIds) as $id) {
                if (! is_string($id) || ! Str::isUuid($id)) {
                    throw new InvalidArgumentException('Rate-card references must be valid identifiers.');
                }
            }

            if ($sectionIds !== [] && RateCardSection::query()->where('product_id', $productId)->whereKey($sectionIds)->count() !== count($sectionIds)) {
                throw new InvalidArgumentException('Rate-card sections must belong to the product being replaced.');
            }

            if ($profileIds !== [] && MediaProfile::query()->where('product_id', $productId)->whereKey($profileIds)->count() !== count($profileIds)) {
                throw new InvalidArgumentException('Rate-card profiles must belong to the product being replaced.');
            }

            RateCardEntry::query()->where('product_id', $productId)->delete();

            foreach (array_chunk($rows, 500) as $chunk) {
                RateCardEntry::query()->insert($chunk);
            }

            return count($rows);
        });
    }
}

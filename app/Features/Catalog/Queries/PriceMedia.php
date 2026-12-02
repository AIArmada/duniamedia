<?php

declare(strict_types=1);

namespace App\Features\Catalog\Queries;

use AIArmada\Products\Models\Product;
use App\Features\Catalog\Api\PricesMedia;
use App\Features\Catalog\Models\MediaProfile;
use App\Features\Catalog\Support\CataloguePricing;
use Illuminate\Support\Str;

final readonly class PriceMedia implements PricesMedia
{
    public function __construct(private CataloguePricing $pricing) {}

    public function unitPriceMinor(string $productId, int $quantity = 1): int
    {
        $product = $this->productWithProfile($productId);

        return $product === null ? 0 : $this->pricing->unitPrice($product, $quantity);
    }

    public function isPubliclyPriced(string $productId): bool
    {
        $product = $this->productWithProfile($productId);

        return $product !== null && $this->pricing->isPubliclyPriced($product);
    }

    public function unitCode(string $productId): ?string
    {
        if (! Str::isUuid($productId)) {
            return null;
        }

        return MediaProfile::query()
            ->where('product_id', $productId)
            ->whereIn('product_id', Product::query()->whereKey($productId)->select('id'))
            ->value('unit_code');
    }

    public function isCheckoutable(string $productId): bool
    {
        $product = $this->productWithProfile($productId);

        return $product !== null && $this->pricing->isCheckoutable($product);
    }

    /** @return array<string, array{unit_code: string|null, publicly_priced: bool}> */
    public function quoteDetailsByProductIds(string ...$productIds): array
    {
        $ids = array_values(array_unique(array_filter($productIds, Str::isUuid(...))));

        if ($ids === []) {
            return [];
        }

        $profiles = MediaProfile::query()->whereIn('product_id', $ids)->get()->keyBy('product_id');
        $details = [];

        foreach (Product::query()->whereKey($ids)->get() as $product) {
            $profile = $profiles->get($product->id);
            $product->setRelation('mediaProfile', $profile);
            $details[$product->id] = [
                'unit_code' => $profile?->unit_code,
                'publicly_priced' => $this->pricing->isPubliclyPriced($product),
            ];
        }

        return $details;
    }

    private function productWithProfile(string $productId): ?Product
    {
        if (! Str::isUuid($productId)) {
            return null;
        }

        $product = Product::query()->find($productId);

        if ($product !== null) {
            $product->setRelation('mediaProfile', MediaProfile::query()->where('product_id', $productId)->first());
        }

        return $product;
    }
}

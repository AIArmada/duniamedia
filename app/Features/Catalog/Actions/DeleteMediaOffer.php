<?php

declare(strict_types=1);

namespace App\Features\Catalog\Actions;

use AIArmada\Products\Actions\DeleteCatalogRecord;
use AIArmada\Products\Models\Product;
use App\Features\Catalog\Models\MediaProfile;
use App\Features\Catalog\Models\RateCardAsset;
use App\Features\Catalog\Models\RateCardBlock;
use App\Features\Catalog\Models\RateCardEntry;
use App\Features\Catalog\Models\RateCardNote;
use App\Features\Catalog\Models\RateCardSection;
use Illuminate\Support\Facades\DB;

final readonly class DeleteMediaOffer
{
    public function __construct(private DeleteCatalogRecord $delete) {}

    public function handle(Product $product): bool
    {
        return DB::transaction(function () use ($product): bool {
            $productId = $product->getKey();

            if (! $this->delete->execute($product)) {
                return false;
            }

            DB::table('media_profile_media_property')
                ->whereIn('media_profile_id', MediaProfile::query()->where('product_id', $productId)->select('id'))
                ->delete();
            DB::table('rate_card_section_media_property')
                ->whereIn('section_id', RateCardSection::query()->where('product_id', $productId)->select('id'))
                ->delete();

            RateCardBlock::query()->where('blockable_type', $product::class)->where('blockable_id', $productId)->delete();
            RateCardEntry::query()->where('product_id', $productId)->delete();
            RateCardNote::query()->where('product_id', $productId)->delete();
            RateCardAsset::query()->where('product_id', $productId)->delete();
            RateCardSection::query()->where('product_id', $productId)->delete();
            MediaProfile::query()->where('product_id', $productId)->delete();

            return true;
        }, 3);
    }
}

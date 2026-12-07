<?php

declare(strict_types=1);

namespace App\Features\Catalog\Models;

use AIArmada\Products\Models\Product;
use App\Shared\Models\BaseModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $product_id
 * @property string|null $media_profile_id
 * @property string|null $section_id
 * @property string $source_file
 * @property string|null $table_key
 * @property string|null $row_label
 * @property string|null $column_label
 * @property string $item
 * @property string|null $unit
 * @property string|float|null $price_rm
 * @property string|float|null $price_incl_sst_rm
 * @property string|null $price_basis
 * @property string|null $confidence
 * @property string|null $notes
 * @property string|null $source_text
 * @property bool $is_package
 * @property bool $is_plan_selectable
 * @property string|null $validity
 * @property string|null $terms
 * @property int $sort_order
 * @property-read RateCardSection|null $rateSection
 * @property-read Product $product
 */
class RateCardEntry extends BaseModel
{
    protected $table = 'rate_card_entries';

    protected function casts(): array
    {
        return [
            'page' => 'integer',
            'price_rm' => 'decimal:2',
            'price_incl_sst_rm' => 'decimal:2',
            'sort_order' => 'integer',
            'is_package' => 'boolean',
            'is_plan_selectable' => 'boolean',
        ];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePubliclyListed(Builder $query): Builder
    {
        return $query->whereHas('rateSection', fn (Builder $section) => $section
            ->whereColumn('rate_card_sections.product_id', 'rate_card_entries.product_id')
            ->where('key', '!=', RateCardSection::MEDIA_VALUE_KEY)
            ->whereHas('product', fn (Builder $product) => $product->visible())
            ->whereHas('channels', fn (Builder $channel) => $channel->where('is_public', true)));
    }

    /** @return BelongsTo<RateCardSection, $this> */
    public function rateSection(): BelongsTo
    {
        return $this->belongsTo(RateCardSection::class, 'section_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function mediaProfile(): BelongsTo
    {
        return $this->belongsTo(MediaProfile::class);
    }
}

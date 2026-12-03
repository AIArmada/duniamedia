<?php

declare(strict_types=1);

namespace App\Features\Catalog\Models;

use AIArmada\Products\Models\Product;
use App\Shared\Models\BaseModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RateCardAsset extends BaseModel
{
    protected $table = 'rate_card_assets';

    protected function casts(): array
    {
        return [
            'width' => 'integer',
            'height' => 'integer',
            'sort_order' => 'integer',
            'is_illustrative' => 'boolean',
        ];
    }

    /** @param Builder<self> $query
     * @return Builder<self>
     */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->where(fn (Builder $assets) => $assets->whereNull('media_property_id')
            ->orWhereHas('mediaProperty', fn (Builder $property) => $property->where('is_public', true)));
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function mediaProperty(): BelongsTo
    {
        return $this->belongsTo(MediaProperty::class);
    }
}

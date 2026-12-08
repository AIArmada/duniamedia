<?php

declare(strict_types=1);

namespace App\Features\Catalog\Queries;

use AIArmada\Products\Enums\ProductVisibility;
use AIArmada\Products\Models\Product;
use App\Features\Catalog\Api\MediaOfferView;
use App\Features\Catalog\Api\PresentsMedia;
use App\Features\Catalog\Models\MediaProfile;
use App\Features\Catalog\Models\MediaProperty;
use App\Features\Catalog\Models\RateCardAsset;
use App\Features\Catalog\Models\RateCardBlock;
use App\Features\Catalog\Support\MediaOffer;
use App\Features\Catalog\Support\RateCardPresenter;
use App\Features\Identity\Api\ResolvesParties;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

final readonly class PresentMedia implements PresentsMedia
{
    public function __construct(private ResolvesParties $parties) {}

    public function view(string $productId): ?MediaOfferView
    {
        if (! Str::isUuid($productId)) {
            return null;
        }

        $product = $this->baseQuery()->find($productId);

        return $product === null ? null : $this->presentMany([$product])[0];
    }

    public function viewBySlug(string $slug): ?MediaOfferView
    {
        $product = $this->baseQuery()->where('slug', $slug)->first();

        return $product === null ? null : $this->presentMany([$product])[0];
    }

    /**
     * @param  iterable<int, string>  $productIds
     * @return list<MediaOfferView>
     */
    public function views(iterable $productIds): array
    {
        $ids = array_values(array_filter(is_array($productIds) ? $productIds : iterator_to_array($productIds, false), Str::isUuid(...)));

        if ($ids === []) {
            return [];
        }

        $products = $this->baseQuery()
            ->whereKey(array_values(array_unique($ids)))
            ->get();
        $views = collect($this->presentMany($products))->keyBy('id');
        $ordered = [];

        foreach ($ids as $id) {
            $view = $views->get($id);

            if ($view !== null) {
                $ordered[] = $view;
            }
        }

        return $ordered;
    }

    /**
     * @return list<MediaOfferView>
     */
    public function featured(int $limit): array
    {
        $products = $this->baseQuery()
            ->visible()
            ->where('is_featured', true)
            ->latest('published_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        return $this->presentMany($products);
    }

    /**
     * @param  list<string>|null  $mediums
     * @return list<MediaOfferView>
     */
    public function similar(string $productId, int $limit, ?array $mediums = null): array
    {
        if (! Str::isUuid($productId) || $limit <= 0) {
            return [];
        }

        $products = $this->baseQuery()
            ->visible()
            ->whereKeyNot($productId)
            ->when($mediums !== null && $mediums !== [], fn (Builder $query) => $query->whereIn('id', MediaProfile::query()->select('product_id')->whereIn('medium', $mediums)))
            ->latest('published_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        return $this->presentMany($products);
    }

    /**
     * @return list<MediaOfferView>
     */
    public function search(string $query, int $limit): array
    {
        $like = '%'.$query.'%';

        $products = $this->baseQuery()
            ->searchable()
            ->where(function (Builder $sub) use ($like): void {
                $sub->whereLike('name', $like)
                    ->orWhereLike('short_description', $like)
                    ->orWhereLike('description', $like)
                    ->orWhereIn('id', MediaProfile::query()->select('product_id')->where(fn (Builder $profile) => $profile
                        ->whereLike('channel_label', $like)
                        ->orWhereLike('location_label', $like)
                        ->orWhereLike('audience_label', $like)
                        ->orWhereIn('media_owner_party_id', $this->parties->searchIds($like))));
            })
            ->latest('published_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        return $this->presentMany($products);
    }

    /** @return Builder<Product> */
    private function baseQuery(): Builder
    {
        return Product::query()
            ->active()
            ->where('visibility', '!=', ProductVisibility::Hidden)
            ->where('slug', 'not like', 'demo-creator-%')
            ->whereIn('id', MediaProfile::query()->select('product_id'))
            ->with('media');
    }

    public function contains(string $productId): bool
    {
        return Str::isUuid($productId) && $this->baseQuery()->whereKey($productId)->exists();
    }

    /** @return list<string> */
    public function availableIds(string ...$productIds): array
    {
        $ids = array_values(array_unique(array_filter($productIds, Str::isUuid(...))));

        return $ids === [] ? [] : $this->baseQuery()->whereKey($ids)->pluck('id')->all();
    }

    /**
     * @return list<MediaOfferView>
     */
    public function activeOffers(): array
    {
        $products = $this->baseQuery()
            ->visible()
            ->orderByDesc('is_featured')
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        return $this->presentMany($products);
    }

    /**
     * @param  iterable<Product>  $products
     * @return list<MediaOfferView>
     */
    public function presentMany(iterable $products): array
    {
        $products = collect($products);

        if ($products->isEmpty()) {
            return [];
        }

        $profiles = MediaProfile::query()->whereIn('product_id', $products->pluck('id')->unique()->values()->all())->get()->keyBy('product_id');
        $ownerIds = [];

        foreach ($products as $product) {
            $profile = $profiles->get($product->id);
            $product->setRelation('mediaProfile', $profile);

            if ($profile instanceof MediaProfile && $profile->media_owner_party_id !== null) {
                $ownerIds[$profile->media_owner_party_id] = $profile->media_owner_party_id;
            }
        }

        $sellers = $this->parties->displayNamesByIds(...array_values($ownerIds));
        $views = [];

        foreach ($products as $product) {
            $views[] = $this->present($product, $sellers);
        }

        return $views;
    }

    /**
     * @return array<string, string>
     */
    public function optionList(): array
    {
        return $this->baseQuery()->visible()->orderBy('name')->orderBy('id')->pluck('name', 'id')->all();
    }

    public function rateSections(string $productId): array
    {
        if (! Str::isUuid($productId)) {
            return [];
        }

        return RateCardPresenter::forProduct($productId);
    }

    public function channels(string $productId): array
    {
        if (! Str::isUuid($productId)) {
            return [];
        }

        return MediaProperty::query()
            ->where('is_public', true)
            ->whereHas('decks', fn (Builder $query) => $query
                ->where('media_profiles.product_id', $productId)
                ->whereIn('media_profiles.product_id', $this->baseQuery()->select('id')))
            ->orderBy('sort_order')
            ->orderBy('media_properties.id')
            ->get()
            ->map(fn ($channel): array => [
                'slug' => $channel->slug,
                'name' => $channel->name,
                'medium' => $channel->medium,
                'hero' => $channel->hero_path,
            ])
            ->all();
    }

    public function assets(string $productId): array
    {
        if (! Str::isUuid($productId)) {
            return [];
        }

        return RateCardAsset::query()
            ->where('product_id', $productId)
            ->whereIn('product_id', $this->baseQuery()->select('id'))
            ->publiclyVisible()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (RateCardAsset $asset): array => [
                'path' => $asset->path,
                'alt' => $asset->alt,
                'caption' => $asset->caption,
                'kind' => $asset->kind,
                'source_url' => $asset->source_url,
                'source_label' => $asset->source_label,
                'credit' => $asset->credit,
                'is_illustrative' => $asset->is_illustrative,
            ])
            ->all();
    }

    public function contentBlocks(string $productId): array
    {
        if (! Str::isUuid($productId)) {
            return [];
        }

        return RateCardBlock::query()
            ->where('blockable_type', Product::class)
            ->where('blockable_id', $productId)
            ->whereIn('blockable_id', $this->baseQuery()->select('id'))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn ($block): array => [
                'type' => $block->type,
                'payload' => $block->payload ?? [],
            ])
            ->all();
    }

    /**
     * @param  array<string, string>  $sellers
     */
    private function present(Product $product, array $sellers): MediaOfferView
    {
        $media = new MediaOffer($product);
        $profile = $product->getRelation('mediaProfile');
        $specifications = is_array($profile?->specifications) ? $profile->specifications : [];
        unset($specifications['documents'], $specifications['source_file']);
        $ownerId = $profile?->media_owner_party_id;
        $seller = $ownerId !== null
            ? ($sellers[$ownerId] ?? null)
            : null;

        return new MediaOfferView(
            id: $product->id,
            slug: (string) $product->slug,
            name: (string) $product->name,
            summary: $product->short_description,
            description: $product->description,
            isFeatured: (bool) $product->is_featured,
            status: $product->status->value,
            medium: $profile?->medium,
            channelLabel: $profile?->channel_label,
            locationLabel: $profile?->location_label,
            audienceLabel: $profile?->audience_label,
            pricingMode: $profile?->pricing_mode,
            priceFrom: $profile?->price_from === null ? null : (float) $profile->price_from,
            availabilityStatus: $profile?->availability_status,
            verifiedAt: $profile?->verified_at?->toIso8601String(),
            sellerName: $seller,
            sellerId: $ownerId,
            imageUrl: $media->displayImage(),
            specifications: $specifications,
            unitCode: $profile?->unit_code,
        );
    }
}

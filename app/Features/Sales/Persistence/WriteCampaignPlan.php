<?php

declare(strict_types=1);

namespace App\Features\Sales\Persistence;

use AIArmada\Cart\Facades\Cart;
use AIArmada\Cart\Features\LiveCart\Actions\MarkCartConverted;
use AIArmada\Cart\Features\LiveCart\Models\CartModel;
use AIArmada\Cart\Support\CartIdentifierResolver;
use AIArmada\Products\Models\Product;
use App\Features\Catalog\Api\MediaOfferView;
use App\Features\Catalog\Api\PresentsMedia;
use App\Features\Catalog\Api\PresentsRateLines;
use App\Features\Catalog\Api\RateLineView;
use App\Features\Sales\Support\RateLineBuyable;
use Closure;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final readonly class WriteCampaignPlan
{
    public function __construct(
        private MarkCartConverted $markCartConverted,
        private PresentsMedia $media,
        private PresentsRateLines $rateLines,
        private CartIdentifierResolver $identifiers,
    ) {}

    /** @param array<string, mixed> $metadata */
    public function create(string $identifier, string $name, array $metadata = []): CartModel
    {
        $instance = 'plan-'.Str::uuid();

        Cart::getCartInstance($instance)->setMetadataBatch(array_merge([
            'name' => $name,
            'status' => 'draft',
        ], $metadata));

        return CartModel::query()
            ->where('identifier', $identifier)
            ->where('instance', $instance)
            ->whereNull('checked_out_at')
            ->first() ?? throw new RuntimeException('The campaign plan could not be created.');
    }

    public function addRateLine(CartModel $plan, RateLineView $line, int $quantity = 1): void
    {
        $this->mutate($plan, function (CartModel $plan) use ($line, $quantity): void {
            if (! $line->isPriced()) {
                throw new InvalidArgumentException('Only priced rate lines can be added to a plan.');
            }

            Cart::getCartInstance($plan->instance)->addBuyable(new RateLineBuyable($line), $quantity);
        });
    }

    public function addOffering(CartModel $plan, Product $product, int $quantity = 1): void
    {
        $offer = $this->media->view($product->id);

        if ($offer === null) {
            throw new InvalidArgumentException('Only active catalogue offerings can be added to a plan.');
        }

        $this->addPresentedOffering($plan, $product, $offer, $quantity);
    }

    public function addPresentedOffering(CartModel $plan, Product $product, MediaOfferView $offer, int $quantity): void
    {
        $this->mutate($plan, function (CartModel $plan) use ($product, $offer, $quantity): void {
            if ($product->id !== $offer->id) {
                throw new InvalidArgumentException('The catalogue offering does not match the product.');
            }

            Cart::getCartInstance($plan->instance)->addBuyable($product, $quantity, [
                'image' => $offer->imageUrl,
                'medium' => $offer->medium,
                'location' => $offer->locationLabel,
            ]);
        });
    }

    public function updateQuantity(CartModel $plan, string $itemId, int $quantity): void
    {
        $this->mutate($plan, function (CartModel $plan) use ($itemId, $quantity): void {
            $cart = Cart::getCartInstance($plan->instance);
            $item = $cart->getItems()->getItem($itemId);

            if ($item === null) {
                abort(404);
            }

            $rateEntryId = $item->attributes->get('rate_entry_id');

            if (is_string($rateEntryId) && $rateEntryId !== '') {
                $line = $this->rateLines->find($rateEntryId);
                abort_unless($line !== null && $line->isPriced() && $line->productId === $item->attributes->get('product_id'), 404);
                $buyable = new RateLineBuyable($line);
            } else {
                $productId = $item->attributes->get('product_id');
                abort_unless(is_string($productId) && $this->media->contains($productId), 404);
                $buyable = Product::query()->findOrFail($productId);
            }

            $cart->updateBuyable($buyable, max(1, $quantity), $itemId);
        });
    }

    public function removeItem(CartModel $plan, string $itemId): void
    {
        $this->mutate($plan, function (CartModel $plan) use ($itemId): void {
            $cart = Cart::getCartInstance($plan->instance);
            abort_unless($cart->getItems()->has($itemId), 404);

            $cart->remove($itemId);
        });
    }

    public function setDetails(CartModel $plan, array $metadata): void
    {
        $this->mutate($plan, function (CartModel $plan) use ($metadata): void {
            Cart::getCartInstance($plan->instance)->setMetadataBatch($metadata);
        });
    }

    public function applyDiscount(CartModel $plan, string $name, string $value): void
    {
        $this->mutate($plan, function (CartModel $plan) use ($name, $value): void {
            Cart::getCartInstance($plan->instance)->addDiscount($name, $value);
        });
    }

    public function removeDiscount(CartModel $plan, string $name): void
    {
        $this->mutate($plan, function (CartModel $plan) use ($name): void {
            Cart::getCartInstance($plan->instance)->removeCondition($name);
        });
    }

    public function clearDiscounts(CartModel $plan): void
    {
        $this->mutate($plan, function (CartModel $plan): void {
            Cart::getCartInstance($plan->instance)->clearConditions();
        });
    }

    public function markConverted(CartModel $plan): void
    {
        $this->mutate($plan, function (CartModel $plan): void {
            $this->markCartConverted->execute($plan);
        });
    }

    public function delete(CartModel $plan): void
    {
        $this->mutate($plan, function (CartModel $plan): void {
            Cart::getCartInstance($plan->instance)->destroy();
        });
    }

    /** @param Closure(CartModel): void $mutation */
    private function mutate(CartModel $plan, Closure $mutation): void
    {
        $plan->getConnection()->transaction(function () use ($plan, $mutation): void {
            $current = CartModel::query()
                ->whereKey($plan->id)
                ->where('identifier', $this->identifiers->resolve())
                ->where('instance', $plan->instance)
                ->where('instance', 'like', 'plan-%')
                ->whereNull('checked_out_at')
                ->lockForUpdate()
                ->first();

            abort_unless($current !== null, 404);

            $mutation($current);
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Features\Sales\Support;

use AIArmada\Cart\Collections\CartCollection;
use AIArmada\Cart\Collections\CartConditionCollection;
use AIArmada\Cart\Facades\Cart;
use AIArmada\Cart\Features\LiveCart\Models\CartModel;
use AIArmada\Cart\Support\CartIdentifierResolver;
use AIArmada\Products\Models\Product;
use App\Features\Catalog\Api\MediaOfferView;
use App\Features\Catalog\Api\RateLineView;
use App\Features\Sales\Persistence\WriteCampaignPlan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class CampaignPlans
{
    public function __construct(private readonly WriteCampaignPlan $writer) {}

    public function identifier(): string
    {
        return app(CartIdentifierResolver::class)->resolve();
    }

    /**
     * @return Collection<int, CartModel>
     */
    public function all(): Collection
    {
        return $this->query()->orderByDesc('updated_at')->orderBy('id')->get();
    }

    public function find(string $instance): ?CartModel
    {
        return $this->query()->where('instance', $instance)->first();
    }

    public function create(string $name, array $metadata = []): CartModel
    {
        return $this->writer->create($this->identifier(), $name, $metadata);
    }

    public function draft(): CartModel
    {
        $instance = (string) session('campaign-plan-draft', '');

        if ($instance !== '' && ($plan = $this->find($instance)) !== null) {
            return $plan;
        }

        $plan = $this->create('Campaign plan '.now()->format('d M Y'));
        session(['campaign-plan-draft' => $plan->instance]);

        return $plan;
    }

    public function addRateLine(CartModel $plan, RateLineView $line, int $quantity = 1): void
    {
        $this->writer->addRateLine($plan, $line, $quantity);
    }

    public function addOffering(CartModel $plan, Product $product, int $quantity = 1): void
    {
        $this->writer->addOffering($plan, $product, $quantity);
    }

    public function addPresentedOffering(CartModel $plan, Product $product, MediaOfferView $offer, int $quantity): void
    {
        $this->writer->addPresentedOffering($plan, $product, $offer, $quantity);
    }

    public function updateQuantity(CartModel $plan, string $itemId, int $quantity): void
    {
        $this->writer->updateQuantity($plan, $itemId, $quantity);
    }

    public function removeItem(CartModel $plan, string $itemId): void
    {
        $this->writer->removeItem($plan, $itemId);
    }

    public function setDetails(CartModel $plan, array $metadata): void
    {
        $this->writer->setDetails($plan, $metadata);
    }

    public function applyDiscount(CartModel $plan, string $name, string $value): void
    {
        $this->writer->applyDiscount($plan, $name, $value);
    }

    public function removeDiscount(CartModel $plan, string $name): void
    {
        $this->writer->removeDiscount($plan, $name);
    }

    public function clearDiscounts(CartModel $plan): void
    {
        $this->writer->clearDiscounts($plan);
    }

    /**
     * @return array{subtotal: int, total: int, discount: int, items: CartCollection, conditions: CartConditionCollection}
     */
    public function summary(CartModel $plan): array
    {
        $cart = Cart::getCartInstance($plan->instance);

        return [
            'subtotal' => $cart->getRawSubtotalWithoutConditions(),
            'total' => $cart->getRawTotal(),
            'discount' => (int) $cart->savings()->getAmount(),
            'items' => $cart->getItems(),
            'conditions' => $cart->getConditions(),
        ];
    }

    public function items(CartModel $plan): CartCollection
    {
        return Cart::getCartInstance($plan->instance)->getItems();
    }

    public function markConverted(CartModel $plan): void
    {
        $this->writer->markConverted($plan);
    }

    public function delete(CartModel $plan): void
    {
        $this->writer->delete($plan);
    }

    /**
     * @return Builder<CartModel>
     */
    private function query(): Builder
    {
        return CartModel::query()
            ->where('identifier', $this->identifier())
            ->where('instance', 'like', 'plan-%')
            ->whereNull('checked_out_at');
    }
}

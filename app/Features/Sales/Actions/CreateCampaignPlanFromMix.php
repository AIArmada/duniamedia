<?php

declare(strict_types=1);

namespace App\Features\Sales\Actions;

use AIArmada\Products\Models\Product;
use App\Features\Catalog\Api\PresentsMedia;
use App\Features\Sales\Api\CampaignPlanReceipt;
use App\Features\Sales\Api\CreatesCampaignPlans;
use App\Features\Sales\Support\CampaignPlans;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class CreateCampaignPlanFromMix implements CreatesCampaignPlans
{
    public function __construct(
        private PresentsMedia $media,
        private CampaignPlans $plans,
    ) {}

    /**
     * @param  list<array{product_id: string, quantity?: int}>  $items
     * @param  array<string, mixed>  $metadata
     * @param  array{name: string, value: string}|null  $discount
     */
    public function createFromOfferings(string $name, array $items, array $metadata = [], ?array $discount = null): CampaignPlanReceipt
    {
        $selection = [];

        foreach ($items as $item) {
            $selection[$item['product_id']] = max(1, (int) ($item['quantity'] ?? 1));
        }

        $views = collect($this->media->views(array_keys($selection)))->keyBy('id');
        if ($views->isEmpty()) {
            throw new InvalidArgumentException('A campaign plan requires at least one active catalogue offering.');
        }

        $products = Product::query()->whereKey($views->keys()->all())->get()->keyBy('id');
        $selection = array_intersect_key($selection, $views->all(), $products->all());

        if ($selection === []) {
            throw new InvalidArgumentException('A campaign plan requires at least one active catalogue offering.');
        }

        return DB::transaction(function () use ($name, $metadata, $selection, $products, $views, $discount): CampaignPlanReceipt {
            $plan = $this->plans->create($name, $metadata);

            foreach ($selection as $productId => $quantity) {
                $this->plans->addPresentedOffering($plan, $products[$productId], $views[$productId], $quantity);
            }

            if ($discount !== null && $discount['name'] !== '') {
                $this->plans->applyDiscount($plan, $discount['name'], $discount['value']);
            }

            return new CampaignPlanReceipt(
                instance: $plan->instance,
                name: (string) $plan->getMetadataValue('name', $name),
                itemCount: count($selection),
            );
        });
    }
}

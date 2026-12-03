<?php

declare(strict_types=1);

namespace App\Features\Catalog\Persistence;

use AIArmada\Products\Models\Product;
use App\Features\Catalog\Models\MediaProperty;
use App\Features\Catalog\Models\RateCardBlock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class WriteRateCardBlocks
{
    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function replaceFor(Product|MediaProperty $model, array $rows): int
    {
        return DB::transaction(function () use ($model, $rows): int {
            RateCardBlock::query()
                ->where('blockable_type', $model::class)
                ->where('blockable_id', $model->getKey())
                ->delete();

            $now = now();

            foreach (array_chunk($rows, 500, true) as $chunk) {
                $records = [];

                foreach ($chunk as $index => $row) {
                    $records[] = [
                        'id' => (string) Str::uuid7(),
                        'blockable_type' => $model::class,
                        'blockable_id' => $model->getKey(),
                        'type' => $row['type'],
                        'payload' => json_encode($row['payload'] ?? [], JSON_THROW_ON_ERROR),
                        'sort_order' => $row['sort_order'] ?? $index,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                RateCardBlock::query()->insert($records);
            }

            return count($rows);
        });
    }
}

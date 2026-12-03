<?php

declare(strict_types=1);

namespace App\Features\Catalog\Persistence;

use AIArmada\Products\Models\Product;
use App\Features\Catalog\Models\RateCardSection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class WriteRateCardSections
{
    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, RateCardSection>
     */
    public function replaceForProduct(Product $product, array $rows): array
    {
        return DB::transaction(function () use ($product, $rows): array {
            DB::table('rate_card_section_media_property')
                ->whereIn('section_id', RateCardSection::query()->where('product_id', $product->id)->select('id'))
                ->delete();

            RateCardSection::query()->where('product_id', $product->id)->delete();

            $records = [];
            $links = [];
            $now = now();

            foreach ($rows as $index => $row) {
                $channels = $row['channel_ids'] ?? [];
                $sectionId = (string) Str::uuid7();

                $records[] = [
                    'id' => $sectionId,
                    'product_id' => $product->id,
                    'key' => $row['key'],
                    'title' => $row['title'],
                    'intro' => $row['intro'] ?? null,
                    'medium' => $row['medium'] ?? null,
                    'sort_order' => $row['sort_order'] ?? $index,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                foreach (array_unique($channels) as $channelId) {
                    $links[] = [
                        'section_id' => $sectionId,
                        'media_property_id' => $channelId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            if ($records === []) {
                return [];
            }

            foreach (array_chunk($records, 500) as $chunk) {
                RateCardSection::query()->insert($chunk);
            }

            foreach (array_chunk($links, 500) as $chunk) {
                DB::table('rate_card_section_media_property')->insert($chunk);
            }

            $models = RateCardSection::query()
                ->where('product_id', $product->id)
                ->whereIn('id', array_column($records, 'id'))
                ->get()
                ->keyBy('id');

            $sections = [];
            foreach ($records as $record) {
                $sections[$record['key']] = $models->get($record['id']) ?? throw new \RuntimeException('Imported rate-card section was not found.');
            }

            return $sections;
        });
    }
}

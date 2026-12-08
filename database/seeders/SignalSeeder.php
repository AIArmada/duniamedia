<?php

namespace Database\Seeders;

use AIArmada\Signals\Features\Ingestion\Api\PropertyAdministration;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Database\Seeder;

class SignalSeeder extends Seeder
{
    public function run(PropertyAdministration $properties): void
    {
        $slug = 'duniamedia-website';
        $property = TrackedProperty::query()->where('slug', $slug)->first();
        $attributes = [
            'slug' => $slug,
            'name' => 'Dunia Media Website',
            'domain' => parse_url((string) config('app.url'), PHP_URL_HOST),
            'type' => 'website',
            'timezone' => config('app.timezone'),
            'currency' => 'MYR',
            'is_active' => true,
        ];

        if ($property === null) {
            $properties->create($attributes);

            return;
        }

        $properties->update((string) $property->getKey(), $attributes);
    }
}

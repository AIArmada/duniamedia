<?php

namespace Database\Seeders;

use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Tax\Actions\SaveTaxClassAction;
use AIArmada\Tax\Actions\SaveTaxRateAction;
use AIArmada\Tax\Actions\SaveTaxZoneAction;
use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use Illuminate\Database\Seeder;

class TaxSeeder extends Seeder
{
    public function run(): void
    {
        $zone = app(SaveTaxZoneAction::class)->execute(
            [
                'code' => 'MY',
                'name' => 'Malaysia',
                'country_id' => AddressCountry::query()->where('iso2', 'MY')->value('id'),
                'is_default' => true,
                'is_active' => true,
            ],
            TaxZone::query()->where('code', 'MY')->value('id'),
        );

        app(SaveTaxClassAction::class)->execute(
            [
                'slug' => 'sst-8',
                'name' => 'SST 8%',
                'description' => 'Malaysian service tax on media and advertising services.',
                'is_default' => true,
                'is_active' => true,
            ],
            TaxClass::query()->where('slug', 'sst-8')->value('id'),
        );

        app(SaveTaxRateAction::class)->execute(
            [
                'zone_id' => $zone->id,
                'tax_class' => 'sst-8',
                'name' => 'Service Tax 8%',
                'rate' => 800,
                'is_compound' => false,
                'is_shipping' => false,
                'priority' => 0,
                'is_active' => true,
            ],
            TaxRate::query()->where('zone_id', $zone->id)->where('tax_class', 'sst-8')->value('id'),
        );
    }
}

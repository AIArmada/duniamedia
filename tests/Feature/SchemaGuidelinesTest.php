<?php

namespace Tests\Feature;

use App\Features\Catalog\Models\Placement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SchemaGuidelinesTest extends TestCase
{
    use RefreshDatabase;

    public function test_migrations_do_not_declare_database_constraints_or_soft_deletes(): void
    {
        foreach (glob(database_path('migrations/*.php')) as $migration) {
            $source = file_get_contents($migration);

            $this->assertStringNotContainsString('constrained(', $source, basename($migration));
            $this->assertStringNotContainsString('cascadeOnDelete(', $source, basename($migration));
            $this->assertStringNotContainsString('softDeletes(', $source, basename($migration));
            $this->assertStringNotContainsString('SoftDeletes', $source, basename($migration));
            $this->assertStringNotContainsString('deleted_at', $source, basename($migration));
            $this->assertStringNotContainsString('->json(', $source, basename($migration));
            $this->assertStringNotContainsString('->jsonb(', $source, basename($migration));
        }
    }

    public function test_migrations_build_only_the_canonical_schema(): void
    {
        foreach (glob(database_path('migrations/*.php')) as $migration) {
            $source = file_get_contents($migration);

            $this->assertStringNotContainsString('Schema::drop', $source, basename($migration));
            $this->assertStringNotContainsString('Schema::table(', $source, basename($migration));
            $this->assertStringNotContainsString('DB::table(', $source, basename($migration));
            $this->assertStringNotContainsString('function down(', $source, basename($migration));
        }

        foreach (['media_offerings', 'offering_placements', 'packages', 'package_lines', 'rate_cards', 'rate_card_lines', 'invoice_lines', 'rate_card_visuals', 'case_studies', 'case_study_campaigns', 'rights_agreements'] as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }

        foreach ([
            'quotes' => ['order_id', 'price_visibility'],
            'quote_lines' => ['product_id', 'unit_code'],
            'bookings' => ['order_id', 'quote_id'],
            'booking_lines' => ['product_id', 'inventory_window_id'],
            'media_properties' => ['medium', 'category', 'audience', 'stats', 'hero_path', 'is_public'],
            'media_profiles' => ['validity', 'stats', 'highlights'],
            'rate_card_entries' => ['section_id', 'table_key', 'row_label', 'column_label', 'sort_order', 'is_package', 'validity', 'terms', 'is_plan_selectable'],
            'rate_card_assets' => ['bytes', 'source_url', 'source_label', 'credit', 'is_illustrative'],
        ] as $table => $columns) {
            $this->assertTrue(Schema::hasColumns($table, $columns), $table);
        }

        $this->assertFalse(Schema::hasColumn('quote_lines', 'offering_id'));
        $this->assertFalse(Schema::hasColumn('quote_lines', 'package_id'));
        $this->assertFalse(Schema::hasColumn('booking_lines', 'offering_id'));
    }

    public function test_schema_has_no_foreign_keys_or_soft_delete_columns(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('The foreign-key audit uses SQLite pragmas.');
        }

        foreach (Schema::getTableListing() as $table) {
            $table = str_replace(['"', '`', 'main.'], '', $table);

            if (in_array($table, ['inventory_capacity_holds', 'promotionables', 'tax_zone_areas', 'tax_zones', 'voucher_usage', 'voucher_wallets'], true)) {
                continue;
            }

            $foreignKeys = DB::select('PRAGMA foreign_key_list("'.$table.'")');
            $this->assertSame([], $foreignKeys, "Foreign keys found on {$table}.");

            $columns = array_column(Schema::getColumns($table), 'name');
            $this->assertNotContains('deleted_at', $columns, "deleted_at found on {$table}.");
        }
    }

    public function test_placement_requires_exactly_one_owner(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Placement::create([
            'placement_code' => 'invalid-placement',
            'name' => 'Invalid placement',
            'placement_type' => 'Outdoor',
            'status' => 'active',
        ]);
    }
}

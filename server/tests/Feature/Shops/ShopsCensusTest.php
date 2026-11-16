<?php

declare(strict_types=1);

namespace Tests\Feature\Shops;

use App\Models\Access\AccessRecord;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\Shops\Shop;
use App\Models\Tools\Tool;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The census of the shops, tools and areas tables (docs/design.md AUD-1, AUD-9, R51): each model declares
 * every column and reference, and no table has a default or a foreign key that acts.
 */
final class ShopsCensusTest extends ShopsTestCase
{
    public function test_the_models_declare_every_column_and_reference(): void
    {
        foreach ([Shop::class, Tool::class, Area::class] as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings([Shop::class, Tool::class, Area::class, Hardware::class, AccessRecord::class]));
    }

    public function test_the_tables_have_no_default_and_no_foreign_key_that_acts(): void
    {
        foreach (['shops', 'tools', 'areas'] as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(['shops', 'tools', 'areas', 'hardware', 'access_records']));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Models\Access\AccessRecord;
use App\Models\Areas\Area;
use App\Models\Areas\AreaAgeLine;
use App\Models\Hardware\Hardware;
use App\Models\Tools\Tool;
use App\Models\Tools\ToolAgeLine;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The tools and areas part's records against the audit path's census (docs/design.md AUD-1, R51): each
 * model declares every column and reference of its table, and no column has a default but the key and
 * the public id, and no reference acts, the age lines' among them. The shops are gone.
 */
final class AreasCensusTest extends AreasTestCase
{
    public function test_the_models_declare_every_column_and_reference(): void
    {
        foreach ([Tool::class, Area::class, ToolAgeLine::class, AreaAgeLine::class] as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings([Tool::class, Area::class, ToolAgeLine::class, AreaAgeLine::class, Hardware::class, AccessRecord::class]));
    }

    public function test_the_tables_have_no_default_and_no_foreign_key_that_acts_and_shops_are_gone(): void
    {
        foreach (['tools', 'areas', 'tool_age_lines', 'area_age_lines'] as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(['tools', 'areas', 'tool_age_lines', 'area_age_lines', 'hardware', 'access_records']));
        $this->assertFalse(Schema::hasTable('shops'));
        $this->assertSame([false, false, false, false], [Schema::hasColumn('areas', 'shop_id'), Schema::hasColumn('areas', 'outside_door'), Schema::hasColumn('tools', 'shop_id'), Schema::hasColumn('hardware', 'shop_id')]);
    }
}

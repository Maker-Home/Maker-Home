<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Contracts\Services\UnitOccupancy;
use App\Enums\WorkingTable;
use App\Models\Services\ServiceHolding;
use App\Models\Services\ServiceHoldingPeriod;
use App\Models\Services\UnitRelease;
use App\Services\Services\HeldUnits;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The holdings part's records pass the audit census (docs/design.md AUD-9, R51): every column and every
 * reference declared, no column the database fills, no foreign key that acts; its working table is on the
 * list; a paid span and a unit found empty are kept as written; a holding's unit is found empty once at
 * most and a line pays for one span at most; and the holdings answer which units are held.
 */
final class ServiceHoldingsCensusTest extends TestCase
{
    /** The part's record tables. */
    private const array TABLES = ['service_holdings', 'service_holding_periods', 'unit_releases'];

    /** The part's record models. */
    private const array MODELS = [ServiceHolding::class, ServiceHoldingPeriod::class, UnitRelease::class];

    public function test_every_holdings_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_holdings_table_has_a_default_or_a_foreign_key_that_acts_and_the_working_table_is_on_the_list(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
        $this->assertSame('service_announcements', WorkingTable::ServiceAnnouncements->value);
        $this->assertNotContains('service_announcements', AuditedModelCensus::recordTables());
    }

    public function test_a_unit_is_released_once_for_a_holding_and_a_line_pays_for_one_span(): void
    {
        $unique = static fn (string $index): string => (string) DB::scalar('select indexdef from pg_indexes where indexname = ?', [$index]);

        $this->assertStringContainsString('UNIQUE INDEX', $unique('unit_releases_service_holding_id_unique'));
        $this->assertStringContainsString('UNIQUE INDEX', $unique('service_holding_periods_invoice_line_id_unique'));
    }

    public function test_the_holdings_answer_which_units_are_held(): void
    {
        $this->assertInstanceOf(HeldUnits::class, $this->app->make(UnitOccupancy::class));
    }
}

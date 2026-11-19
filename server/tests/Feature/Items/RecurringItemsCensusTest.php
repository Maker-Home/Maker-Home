<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\Items\UnitOccupancy;
use App\Enums\WorkingTable;
use App\Models\Items\RecurringItem;
use App\Models\Items\RecurringItemPeriod;
use App\Models\Items\UnitRelease;
use App\Services\Items\HeldUnits;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The holdings part's records pass the audit census (docs/design.md AUD-9, R51): every column and every
 * reference declared, no column the database fills, no foreign key that acts; its working table is on the
 * list; a paid span and a unit found empty are kept as written; a holding's unit is found empty once at
 * most and a line pays for one span at most; and the holdings answer which units are held.
 */
final class RecurringItemsCensusTest extends TestCase
{
    /** The part's record tables. */
    private const array TABLES = ['recurring_items', 'recurring_item_periods', 'unit_releases'];

    /** The part's record models. */
    private const array MODELS = [RecurringItem::class, RecurringItemPeriod::class, UnitRelease::class];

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
        $this->assertSame('item_announcements', WorkingTable::ItemAnnouncements->value);
        $this->assertNotContains('item_announcements', AuditedModelCensus::recordTables());
    }

    public function test_a_unit_is_released_once_for_a_holding_and_a_line_pays_for_one_span(): void
    {
        $unique = static fn (string $index): string => (string) DB::scalar('select indexdef from pg_indexes where indexname = ?', [$index]);

        $this->assertStringContainsString('UNIQUE INDEX', $unique('unit_releases_recurring_item_id_unique'));
        $this->assertStringContainsString('UNIQUE INDEX', $unique('recurring_item_periods_invoice_line_id_unique'));
    }

    public function test_a_span_is_paid_by_a_line_or_given_under_included_units_names_a_membership_only_under_a_row_and_a_row_names_one_record(): void
    {
        $definition = static fn (string $name): string => (string) DB::scalar('select pg_get_constraintdef(oid) from pg_constraint where conname = ?', [$name]);

        $this->assertSame('CHECK (((invoice_line_id IS NULL) OR (item_included_unit_id IS NULL)))', $definition('recurring_item_periods_paid_or_included'));
        $this->assertSame('CHECK (((membership_id IS NULL) OR (item_included_unit_id IS NOT NULL)))', $definition('recurring_item_periods_membership_under_a_row'));
        $this->assertSame('CHECK ((num_nonnulls(plan_id, role_id, certification_id) = 1))', $definition('item_included_units_one_record'));
    }

    public function test_the_holdings_answer_which_units_are_held(): void
    {
        $this->assertInstanceOf(HeldUnits::class, $this->app->make(UnitOccupancy::class));
    }
}

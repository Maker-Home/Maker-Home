<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Models\Items\Item;
use App\Models\Items\ItemIncludedUnit;
use App\Models\Items\ItemPicture;
use App\Models\Items\ItemPrice;
use App\Models\Items\ItemUnit;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The items part's records pass the audit census (docs/design.md AUD-9, R51): every column and every
 * reference declared, no column the database fills, no foreign key that acts; and the database holds a
 * price and a grace to nothing or more, a unit's number to its own within its item, and a row of included
 * units to one unit or more, offered once for an item and a plan.
 */
final class ItemsCensusTest extends TestCase
{
    /** The part's record tables. */
    private const array TABLES = ['items', 'item_prices', 'item_units', 'item_pictures', 'item_included_units'];

    /** The part's record models. */
    private const array MODELS = [Item::class, ItemPrice::class, ItemUnit::class, ItemPicture::class, ItemIncludedUnit::class];

    public function test_every_items_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_items_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_a_price_and_a_grace_are_nothing_or_more_and_a_number_is_its_own_among_units_in_use(): void
    {
        $definition = static fn (string $name): string => (string) DB::scalar('select pg_get_constraintdef(oid) from pg_constraint where conname = ?', [$name]);

        $this->assertSame('CHECK ((price_amount >= 0))', $definition('item_prices_price_not_below_nothing'));
        $this->assertSame('CHECK ((grace_period_seconds >= 0))', $definition('items_grace_not_below_nothing'));
        $index = (string) DB::scalar('select indexdef from pg_indexes where indexname = ?', ['item_units_number_own_within_item']);
        $this->assertStringContainsString('UNIQUE INDEX', $index);
        $this->assertStringContainsString('lower(number)', $index);
        $this->assertStringContainsString('WHERE (retired_at IS NULL)', $index);
        $this->assertSame('CHECK ((units >= 1))', $definition('item_included_units_at_least_one'));
        $offeredOnce = (string) DB::scalar('select indexdef from pg_indexes where indexname = ?', ['item_included_units_offered_once']);
        $this->assertStringContainsString('UNIQUE INDEX', $offeredOnce);
        $this->assertStringContainsString('WHERE offered', $offeredOnce);
    }
}

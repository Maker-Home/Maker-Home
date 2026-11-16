<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Models\Pricing\DiscountCode;
use App\Models\Pricing\DiscountRedemption;
use App\Models\Pricing\LineTypeTaxClass;
use App\Models\Pricing\Tax;
use App\Models\Pricing\TaxClass;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The pricing part's records pass the audit census (docs/design.md AUD-9, R51): every column and every
 * reference declared, no column the database fills, no foreign key that acts; and the database holds a
 * rate, a code and its amount to their bounds.
 */
final class PricingCensusTest extends TestCase
{
    /** The part's record tables. */
    private const array TABLES = ['tax_classes', 'line_type_tax_classes', 'taxes', 'discount_codes', 'discount_redemptions'];

    /** The part's record models. */
    private const array MODELS = [TaxClass::class, LineTypeTaxClass::class, Tax::class, DiscountCode::class, DiscountRedemption::class];

    public function test_every_pricing_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_pricing_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_a_rate_is_a_share_of_the_whole_and_a_code_takes_off_one_way_more_than_nothing(): void
    {
        $definition = static fn (string $name): string => (string) DB::scalar('select pg_get_constraintdef(oid) from pg_constraint where conname = ?', [$name]);

        $this->assertSame('CHECK (((rate_millionths >= 0) AND (rate_millionths <= 1000000)))', $definition('taxes_rate_in_bounds'));
        $this->assertSame('CHECK ((((amount_off IS NULL) <> (share_off_millionths IS NULL)) AND ((amount_off IS NULL) = (amount_off_currency IS NULL))))', $definition('discount_codes_one_way_off'));
        $this->assertStringContainsString('amount_off > 0', $definition('discount_codes_off_in_bounds'));
    }
}

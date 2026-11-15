<?php

declare(strict_types=1);

namespace Tests\Feature\Checkouts;

use App\Models\Checkouts\Checkout;
use App\Models\Checkouts\CheckoutLine;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The checkouts part's records pass the audit census (docs/design.md AUD-9, R51): every column and every
 * reference declared, no column the database fills, no foreign key that acts; a checkout charges
 * something or saves a method, and a redirect's addresses and its state are given together.
 */
final class CheckoutsCensusTest extends TestCase
{
    /** The part's records. */
    private const array MODELS = [Checkout::class, CheckoutLine::class];

    /** The part's record tables. */
    private const array TABLES = ['checkouts', 'checkout_lines'];

    public function test_every_checkouts_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_checkouts_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_a_checkout_charges_or_saves_and_gives_a_redirect_whole(): void
    {
        $this->assertSame(
            "CHECK (((amount > 0) OR (method_saving <> 'none'::text)))",
            DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'checkouts_saves_or_charges'"),
        );
        $this->assertSame(
            'CHECK ((((return_state IS NULL) = (return_address IS NULL)) AND ((return_state IS NULL) = (cancel_address IS NULL))))',
            DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'checkouts_return_together'"),
        );
    }
}

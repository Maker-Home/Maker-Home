<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\Payments\MethodRemoval;
use App\Models\Payments\PaymentMethod;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The payments part's records pass the audit census (docs/design.md AUD-9, R51): every column and every
 * reference declared, no column the database fills, no foreign key that acts; a person has one saved
 * method at a time, and only a failed charge says why it failed.
 */
final class PaymentsCensusTest extends TestCase
{
    /** The part's records. */
    private const array MODELS = [PaymentMethod::class, Charge::class, ChargeLine::class, MethodRemoval::class];

    /** The part's record tables. */
    private const array TABLES = ['payment_methods', 'charges', 'charge_lines', 'method_removals'];

    public function test_every_payments_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_payments_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_a_person_has_one_saved_method_and_only_a_failed_charge_says_why(): void
    {
        $this->assertSame(
            'CREATE UNIQUE INDEX payment_methods_one_live ON public.payment_methods USING btree (person_id) WHERE ((saved_at IS NOT NULL) AND (ended_at IS NULL))',
            DB::scalar("select pg_get_indexdef(indexrelid) from pg_index where indexrelid = 'payment_methods_one_live'::regclass"),
        );
        $this->assertSame(
            "CHECK (((state = 'failed'::text) = (failure_reason IS NOT NULL)))",
            DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'charges_failed_why'"),
        );
    }
}

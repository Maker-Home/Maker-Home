<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Recovery\MethodRequest;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryCaseLine;
use App\Models\Recovery\RecoveryCaseNote;
use App\Models\Recovery\RecoveryClosure;
use App\Models\Recovery\RecoveryHold;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The recovery part's records pass the audit census (docs/design.md AUD-9, R51): every column and every
 * reference declared, no column the database fills, no foreign key that acts; a case names the charge
 * that failed exactly when it had one, a case has one hold not yet released, and is closed once.
 */
final class RecoveryCensusTest extends TestCase
{
    /** The part's records. */
    private const array MODELS = [RecoveryCase::class, RecoveryCaseLine::class, RecoveryHold::class, RecoveryClosure::class, RecoveryCaseNote::class, MethodRequest::class];

    /** The part's record tables. */
    private const array TABLES = ['recovery_cases', 'recovery_case_lines', 'recovery_holds', 'recovery_closures', 'recovery_case_notes', 'method_requests'];

    public function test_every_recovery_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_recovery_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_a_case_names_its_failed_charge_has_one_live_hold_and_is_closed_once(): void
    {
        $this->assertSame(
            "CHECK (((cause = ANY (ARRAY['noSavedMethod'::text, 'subscriptionNotPaid'::text, 'invoiceNotPaid'::text])) = (failed_charge_id IS NULL)))",
            DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'recovery_cases_charge_when_charged'"),
        );
        $this->assertSame(
            'CREATE UNIQUE INDEX recovery_holds_one_live ON public.recovery_holds USING btree (recovery_case_id) WHERE (released_at IS NULL)',
            DB::scalar("select pg_get_indexdef(indexrelid) from pg_index where indexrelid = 'recovery_holds_one_live'::regclass"),
        );
        $this->assertSame(1, DB::table('pg_indexes')->where('tablename', 'recovery_closures')->where('indexdef', 'like', '%UNIQUE%(recovery_case_id)%')->count());
    }
}

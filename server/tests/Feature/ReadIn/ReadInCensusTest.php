<?php

declare(strict_types=1);

namespace Tests\Feature\ReadIn;

use App\Enums\WorkingTable;
use App\Models\Concerns\KeptAsWritten;
use App\Models\ReadIn\CompanyTransaction;
use App\Models\ReadIn\OutsideSale;
use App\Models\ReadIn\OutsideSaleRefund;
use App\Models\ReadIn\Payout;
use App\Models\ReadIn\PayoutCharge;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The read-in part's records pass the audit census (docs/design.md AUD-9, R51): every column and every
 * reference declared, no column the database fills, no foreign key that acts; a payout adds up and is
 * read once for its plugin, a charge once in its payout, a sale taken outside once for its plugin, and a
 * payment company's transaction once for its plugin and kept as written; and its marks are a working table,
 * not a record.
 */
final class ReadInCensusTest extends TestCase
{
    /** The part's records. */
    private const array MODELS = [Payout::class, PayoutCharge::class, OutsideSale::class, OutsideSaleRefund::class, CompanyTransaction::class];

    /** The part's record tables. */
    private const array TABLES = ['payouts', 'payout_charges', 'outside_sales', 'outside_sale_refunds', 'company_transactions'];

    public function test_every_read_in_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_read_in_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
        $this->assertNotContains('read_in_marks', AuditedModelCensus::recordTables());
        $this->assertSame('read_in_marks', WorkingTable::ReadInMarks->value);
    }

    public function test_a_payout_adds_up_and_is_read_once_and_a_charge_once_in_its_payout(): void
    {
        $this->assertSame(
            'CHECK ((net = (((gross - returned) - fees) + adjustments)))',
            DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'payouts_net_adds_up'"),
        );
        $this->assertSame(1, DB::table('pg_indexes')->where('tablename', 'payouts')->where('indexdef', 'like', '%UNIQUE%(plugin_id, company_reference)%')->count());
        $this->assertSame(1, DB::table('pg_indexes')->where('tablename', 'payout_charges')->where('indexdef', 'like', '%UNIQUE%(payout_id, company_reference)%')->count());
    }

    public function test_a_sale_taken_outside_is_read_once_for_its_plugin_and_kept_as_written(): void
    {
        $this->assertSame(1, DB::table('pg_indexes')->where('tablename', 'outside_sales')->where('indexdef', 'like', '%UNIQUE%(plugin_id, company_reference)%')->count());
        foreach ([OutsideSale::class, OutsideSaleRefund::class] as $model) {
            $this->assertContains(KeptAsWritten::class, class_uses($model), 'A sale and its refunds are never changed.');
        }
    }

    public function test_a_company_s_transaction_is_read_once_for_its_plugin_and_kept_as_written(): void
    {
        $this->assertSame(1, DB::table('pg_indexes')->where('tablename', 'company_transactions')->where('indexdef', 'like', '%UNIQUE%(plugin_id, company_reference)%')->count());
        $this->assertContains(KeptAsWritten::class, class_uses(CompanyTransaction::class), 'A transaction read in is never changed.');
    }
}

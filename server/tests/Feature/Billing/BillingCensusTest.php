<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Models\Billing\AccountBillingDay;
use App\Models\Billing\InvoiceRenewal;
use App\Models\Billing\RenewalResumption;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The billing part's record passes the audit census (docs/design.md AUD-9, R51): every column and every
 * reference declared, no column the database fills, no foreign key that acts; and a row names exactly
 * one account.
 */
final class BillingCensusTest extends TestCase
{
    /** The part's record tables. */
    private const array TABLES = ['billing_days', 'invoice_renewals', 'renewal_resumptions'];

    public function test_every_billing_model_declares_every_column_and_reference(): void
    {
        $this->assertContains(AccountBillingDay::class, AuditedModelCensus::applicationModels());
        $this->assertContains(InvoiceRenewal::class, AuditedModelCensus::applicationModels());
        $this->assertContains(RenewalResumption::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([AccountBillingDay::class, InvoiceRenewal::class, RenewalResumption::class]));
    }

    public function test_no_billing_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_a_billing_day_names_exactly_one_account(): void
    {
        $definition = DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'billing_days_one_account'");

        $this->assertSame('CHECK (((person_id IS NULL) <> (household_id IS NULL)))', $definition);
    }
}

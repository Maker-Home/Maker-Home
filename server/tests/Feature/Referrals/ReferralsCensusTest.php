<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Models\Referrals\Referral;
use App\Models\Referrals\ReferralCode;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The referrals part's records pass the audit census (docs/design.md AUD-9, R51): every column and every
 * reference declared, no column the database fills, no foreign key that acts; and a settlement is one of its
 * values and is written with the moment it was settled.
 */
final class ReferralsCensusTest extends TestCase
{
    public function test_every_referrals_model_declares_every_column_and_reference_and_no_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        $models = [ReferralCode::class, Referral::class];
        foreach ($models as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        foreach (['referral_codes', 'referrals'] as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }

        $this->assertSame([], AuditedModelCensus::findings($models));
        $this->assertSame([], AuditedModelCensus::tableFindings(['referral_codes', 'referrals']));
    }

    public function test_a_settlement_is_one_of_its_values_and_comes_with_its_moment(): void
    {
        $this->assertSame("CHECK (((settlement IS NULL) OR (settlement = ANY (ARRAY['rewarded'::text, 'samePlan'::text, 'referrerNotRenewing'::text, 'referrerNotMember'::text]))))", DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'referrals_settlement_values'"));
        $this->assertSame('CHECK (((settled_at IS NULL) = (settlement IS NULL)))', DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'referrals_settled_together'"));
    }
}

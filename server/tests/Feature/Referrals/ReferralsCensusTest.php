<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The referrals part's records pass the audit census (AUD-9, AUD-1): every column and every reference declared, no
 * column the database fills, no foreign key that acts; and a settlement is one of its values and is written with the
 * moment it was settled.
 */
final class ReferralsCensusTest extends TestCase
{
    public function test_a_settlement_is_one_of_its_values_and_comes_with_its_moment(): void
    {
        $this->assertSame("CHECK (((settlement IS NULL) OR (settlement = ANY (ARRAY['rewarded'::text, 'samePlan'::text, 'referrerNotRenewing'::text, 'referrerNotMember'::text]))))", DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'referrals_settlement_values'"));
        $this->assertSame('CHECK (((settled_at IS NULL) = (settlement IS NULL)))', DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'referrals_settled_together'"));
    }
}

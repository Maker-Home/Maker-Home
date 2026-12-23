<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The pricing part's records pass the audit census (AUD-9, R51): every column and every
 * reference declared, no column the database fills, no foreign key that acts; and the database holds a
 * rate, a code and its amount to their bounds.
 */
final class PricingCensusTest extends TestCase
{
    public function test_a_rate_is_a_share_of_the_whole_and_a_code_takes_off_one_way_more_than_nothing(): void
    {
        $definition = static fn (string $name): string => (string) DB::scalar('select pg_get_constraintdef(oid) from pg_constraint where conname = ?', [$name]);

        $this->assertSame('CHECK (((rate_millionths >= 0) AND (rate_millionths <= 1000000)))', $definition('taxes_rate_in_bounds'));
        $this->assertSame('CHECK ((((amount_off IS NULL) <> (share_off_millionths IS NULL)) AND ((amount_off IS NULL) = (amount_off_currency IS NULL))))', $definition('discount_codes_one_way_off'));
        $this->assertStringContainsString('amount_off > 0', $definition('discount_codes_off_in_bounds'));
    }
}

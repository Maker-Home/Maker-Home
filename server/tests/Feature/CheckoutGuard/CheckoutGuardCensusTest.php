<?php

declare(strict_types=1);

namespace Tests\Feature\CheckoutGuard;

use App\Enums\WorkingTable;
use App\Models\CheckoutGuard\CheckoutPause;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The checkout guard's record passes the audit census (docs/design.md AUD-9, R51, D154): every column
 * declared, no column the database fills, no foreign key that acts; at most one pause holds; and its
 * counts are a working table, not a record.
 */
final class CheckoutGuardCensusTest extends TestCase
{
    public function test_the_pause_declares_every_column_and_its_table_has_no_default_or_acting_key(): void
    {
        $this->assertContains(CheckoutPause::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([CheckoutPause::class]));
        $this->assertContains('checkout_pauses', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['checkout_pauses']));
    }

    public function test_at_most_one_pause_holds_and_the_counts_are_working_state(): void
    {
        $this->assertSame(
            'CREATE UNIQUE INDEX checkout_pauses_one_holds ON public.checkout_pauses USING btree ((true)) WHERE (resumed_at IS NULL)',
            DB::scalar("select pg_get_indexdef(indexrelid) from pg_index where indexrelid = 'checkout_pauses_one_holds'::regclass"),
        );
        $this->assertNotContains('checkout_attempt_counts', AuditedModelCensus::recordTables());
        $this->assertSame('checkout_attempt_counts', WorkingTable::CheckoutAttemptCounts->value);
    }
}

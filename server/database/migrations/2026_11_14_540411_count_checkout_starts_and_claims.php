<?php

/*
 * The checkout guard counts the starts of checkouts and keeps its claims (docs/design.md SEC-12).
 *
 * A start is counted when the guard lets a checkout begin, before anything is sent to the payment
 * company, so the checkouts in flight from one source are bounded before any outcome is known: the
 * counts gain `starts`, beside the outcomes and declines they already hold. A working table may carry
 * a default (R51 binds record tables), and every row already there started nothing the guard counted.
 *
 * The claims are working state too (D154): a row inserted once, so that an outcome noted again for the
 * same attempt is counted once, and a change of checkout for everybody, or a source reaching its own
 * number, is alerted or logged once in a window. They are purged with the counts.
 *
 * A pause gains a cause of its own: the guard closed public checkout because the declines of every
 * public form together reached the number that asks a challenge and no challenge could be had.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the starts, the claims and the cause.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE checkout_attempt_counts ADD COLUMN starts integer NOT NULL DEFAULT 0');

        Schema::create('checkout_guard_claims', function (Blueprint $table): void {
            $table->text('claim_kind');
            $table->text('claim_key');
            $table->timestampTz('claimed_at', 6);

            $table->primary(['claim_kind', 'claim_key']);
            $table->index('claimed_at');
        });

        DB::statement('ALTER TABLE checkout_pauses DROP CONSTRAINT checkout_pauses_cause');
        DB::statement("ALTER TABLE checkout_pauses ADD CONSTRAINT checkout_pauses_cause CHECK (cause IN ('byHand', 'declines', 'noChallenge'))");
    }
};

<?php

/*
 * The checkout guard (docs/design.md SEC-12, SEC-15, SEC-29): the pauses of public checkout, and the
 * counts the guard judges by.
 *
 * A pause is a record, audited, with a public id: what made it (an admin's step, or the declines past
 * the setting's number), why in words, when it began and when it was resumed. Who paused and who resumed
 * is the audit trail's, which names the actor of each change. At most one pause holds at a time, which a
 * partial unique index keeps, so two automatic pauses at once make one. No column has a default and no
 * foreign key acts (R51).
 *
 * The counts are working state (D154): one row for each source a checkout's outcome is counted by (an
 * address, an email address's fingerprint, a payment method's fingerprint, a link, an event) and each
 * minute, with the attempts and the declines in it, so a burst is one row a source a minute and not a
 * row each. The guard reads the rows of its window and purges older ones.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the tables and the checks that hold their rules.
     */
    public function up(): void
    {
        Schema::create('checkout_pauses', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('cause');
            $table->text('reason');
            $table->timestampTz('paused_at', 6);
            $table->timestampTz('resumed_at', 6)->nullable();
            $table->timestampsTz(6);
        });
        DB::statement('CREATE UNIQUE INDEX checkout_pauses_one_holds ON checkout_pauses ((true)) WHERE resumed_at IS NULL');
        DB::statement("ALTER TABLE checkout_pauses ADD CONSTRAINT checkout_pauses_cause CHECK (cause IN ('byHand', 'declines'))");
        DB::statement('ALTER TABLE checkout_pauses ADD CONSTRAINT checkout_pauses_resumed_after CHECK (resumed_at IS NULL OR resumed_at >= paused_at)');
        DB::statement('CREATE INDEX checkout_pauses_resumed_at ON checkout_pauses (resumed_at)');

        Schema::create('checkout_attempt_counts', function (Blueprint $table): void {
            $table->text('source_kind');
            $table->text('source_key');
            $table->timestampTz('minute_start', 6);
            $table->integer('attempts');
            $table->integer('declines');
            $table->timestampTz('first_at', 6);
            $table->timestampTz('last_at', 6);

            $table->primary(['source_kind', 'source_key', 'minute_start']);
            $table->index('minute_start');
        });
    }
};

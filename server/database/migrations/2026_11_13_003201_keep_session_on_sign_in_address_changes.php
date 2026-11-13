<?php

/*
 * A change of a sign-in address keeps what only the server needs of it (docs/design.md SEC-21, MEM-21,
 * R89): the sign-in session the person made it in, which is kept when every other of theirs ends, and
 * whether the change ends the person's other browsers' sessions at all, which a change made by a merge
 * does not (the merge ends the sessions of the sign-in it discards itself). So the hook
 * `signInAddress.changed` no longer carries the session to every outside subscriber, and a session made
 * before the latest change that ends sessions is not live whether or not the listener has run.
 *
 * The changes stored before are taken as ending nothing: their listeners ran, or were left to run, as
 * they were written. The new column is added open, filled, and then closed, since no column of a record
 * table has a database default (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the two columns.
     */
    public function up(): void
    {
        Schema::table('sign_in_address_changes', function (Blueprint $table): void {
            $table->foreignId('sign_in_session_id')->nullable()->constrained('sign_in_sessions');
            $table->boolean('ends_other_sessions')->nullable();
            $table->index(['person_id', 'created_at']);
        });
        DB::statement('UPDATE sign_in_address_changes SET ends_other_sessions = false');
        Schema::table('sign_in_address_changes', function (Blueprint $table): void {
            $table->boolean('ends_other_sessions')->nullable(false)->change();
        });
    }
};

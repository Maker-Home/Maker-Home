<?php

/*
 * Single-purpose links (docs/design.md SEC-32, API-19, R56).
 *
 * A link (`single_purpose_links`) is of one kind, for one record of that kind's subject (by the record's
 * public id), sent to a person or to an address that belongs to no person on record, and never to both.
 * It keeps the fingerprint of its secret and never the secret, and the end its kind's setting gave it.
 * Whether it still works is derived when it is exchanged: from its end, from whether its kind works once
 * and it was exchanged before, and from whether its record still stands, which the record's own part
 * answers.
 *
 * An exchange (`link_exchanges`) records that a link was swapped for a token, and the sign-in session
 * the token names, one session for each exchange; it is how a screen says a link was opened.
 *
 * A link's token names a sign-in session of the kind `link`, so a session may now name no person and
 * stand for an address instead (R56): `person_id` may be empty, and `address` holds the address where it
 * is. One of the two is always there. The record a link's session stands for is its link's, reached
 * through its exchange, and is not written a second time.
 *
 * Like every record table, none has a default but its key and public id, and their references act on
 * nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the two tables, and let a sign-in session stand for an address with no person.
     */
    public function up(): void
    {
        Schema::create('single_purpose_links', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('kind');
            $table->text('subject');
            $table->foreignId('person_id')->nullable()->constrained('people');
            $table->text('address')->nullable();
            $table->text('fingerprint')->unique();
            $table->timestampTz('expires_at', 6);
            $table->timestampsTz(6);

            $table->index(['kind', 'subject']);
            $table->index('person_id');
        });
        DB::statement('ALTER TABLE single_purpose_links ADD CONSTRAINT single_purpose_links_person_or_address CHECK ((person_id IS NULL) <> (address IS NULL))');

        Schema::table('sign_in_sessions', function (Blueprint $table): void {
            $table->text('address')->nullable();
        });
        DB::statement('ALTER TABLE sign_in_sessions ALTER COLUMN person_id DROP NOT NULL');
        DB::statement('ALTER TABLE sign_in_sessions ADD CONSTRAINT sign_in_sessions_person_or_address CHECK (person_id IS NOT NULL OR address IS NOT NULL)');

        Schema::create('link_exchanges', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('single_purpose_link_id')->constrained('single_purpose_links');
            $table->foreignId('sign_in_session_id')->unique()->constrained('sign_in_sessions');
            $table->timestampsTz(6);

            $table->index(['single_purpose_link_id', 'id']);
        });
    }
};

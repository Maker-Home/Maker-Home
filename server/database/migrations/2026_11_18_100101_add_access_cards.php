<?php

/*
 * The access cards (docs/design.md ACC-6, ACC-18, D195, AUD-9): `access_cards`, a record, one row for each
 * time a card is assigned to a person.
 *
 * A row holds the person, the name the card is listed by, the card's number twice and, once it is
 * unassigned, the moment it was. The number is kept as a keyed digest, in hexadecimal, by which a scan is
 * matched, and encrypted under the keyring, so that the server can read it back for the list a door keeps
 * for when the network is down; neither is ever shown. A card's digest is unique among the rows not
 * unassigned, so one card is assigned to one person at a time, and a card handed back and assigned again
 * is a new row. An unassigned row is never assigned again. Who assigned and unassigned each is the audit
 * trail's. Like every record table, it has no default but its key and public id, and its reference acts
 * on nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of access cards.
     */
    public function up(): void
    {
        Schema::create('access_cards', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->text('name');
            $table->text('number_digest');
            $table->text('encrypted_number');
            $table->timestampTz('unassigned_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index(['person_id', 'id']);
            $table->index('number_digest');
        });
        DB::statement('CREATE UNIQUE INDEX access_cards_number_digest_assigned ON access_cards (number_digest) WHERE unassigned_at IS NULL');
        DB::statement("ALTER TABLE access_cards ADD CONSTRAINT access_cards_number_digest_shape CHECK (number_digest ~ '^[0-9a-f]{64}$')");
        DB::statement('ALTER TABLE access_cards ADD CONSTRAINT access_cards_name_length CHECK (char_length(name) BETWEEN 1 AND 100)');
        DB::statement('ALTER TABLE access_cards ADD CONSTRAINT access_cards_unassigned_after_assigned CHECK (unassigned_at IS NULL OR unassigned_at >= created_at)');
    }
};

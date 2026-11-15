<?php

/*
 * A message to an address that is no person's (docs/design.md MSG-3, SEC-14): the email that asks the owner
 * of an address a stranger typed to confirm a mailing list sign-up. Such a message names no person and no
 * shared place, only its email address, so the check that every message is a person's or a shared place's
 * now also takes an email to an address alone. A post to a shared place still names no person.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Replace the check.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE messages DROP CONSTRAINT messages_person_or_place');
        DB::statement("ALTER TABLE messages ADD CONSTRAINT messages_person_or_place CHECK ((person_id IS NOT NULL AND place IS NULL) OR (person_id IS NULL AND place IS NOT NULL) OR (person_id IS NULL AND place IS NULL AND channel = 'email' AND address IS NOT NULL))");
    }
};

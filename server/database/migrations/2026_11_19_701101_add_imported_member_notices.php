<?php

/*
 * Which notice asking a member brought by the import for what they lack was sent (docs/design.md MIG-24):
 * `imported_member_notices`, a working table, so the daily job that asks each such member for a waiver
 * not on file and for their ID check, with reminders a setting's days apart, sends each notice once
 * however often it runs.
 *
 * A row names the person asked, the notice that asks it and its number among the notices of that one.
 * Whether a person is asked is never read from here: a waiver not on file, an ID check not on record and
 * a membership in good standing or in grace are worked out at each run (P6). A merge moves a row to the
 * person kept, and drops one the kept person has already.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of notices sent.
     */
    public function up(): void
    {
        Schema::create('imported_member_notices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('person_id')->constrained('people');
            $table->text('notification_key');
            $table->integer('number');
            $table->timestampTz('sent_at', 6);

            $table->unique(['person_id', 'notification_key', 'number']);
        });
    }
};

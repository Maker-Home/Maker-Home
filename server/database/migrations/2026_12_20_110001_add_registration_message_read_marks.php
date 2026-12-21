<?php

/*
 * How far each person has read each registration's thread (docs/design.md EVT-46):
 * `registration_message_read_marks`, a working table, one row for a person and a thread, written when they open
 * the thread or reply, holding the moment up to which they read it. How many messages are unread to them is
 * worked out from it and the messages at each read, and never stored (P6). It names a person, so a merge moves
 * its rows.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of read marks.
     */
    public function up(): void
    {
        Schema::create('registration_message_read_marks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('registration_id')->constrained('registrations');
            $table->foreignId('person_id')->constrained('people');
            $table->timestampTz('read_at', 6);

            $table->unique(['registration_id', 'person_id']);
            $table->index('person_id');
        });
    }
};

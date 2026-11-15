<?php

/*
 * The code that confirms a person's phone number (docs/design.md SEC-14, MSG-9), a working table:
 * `phone_confirmation_codes` holds at most one row for a person, the code standing for them now, so a
 * new code ends the one before by taking its place.
 *
 * A row names the person, a keyed fingerprint of the number in full form that the code was asked for,
 * and a keyed fingerprint of the code once it is made, null until the job that texts it has made it;
 * never the number or the code. It keeps when the code was asked for and when it ends, how many wrong
 * answers it had (each answer counted before it is checked, and the count taken back when it was right),
 * and when it was used. The confirmation itself is the person's record: the row is the working state
 * that leads to it.
 *
 * The reference to the person acts on nothing (R51); a merge removes the merged person's row.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('phone_confirmation_codes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->unique()->constrained('people');
            $table->text('number_fingerprint');
            $table->text('code_fingerprint')->nullable();
            $table->timestampTz('asked_at', 6);
            $table->timestampTz('ends_at', 6);
            $table->integer('wrong_answers');
            $table->timestampTz('used_at', 6)->nullable();
        });
        DB::statement('ALTER TABLE phone_confirmation_codes ADD CONSTRAINT phone_confirmation_codes_wrong_answers_counted CHECK (wrong_answers >= 0)');
    }
};

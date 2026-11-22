<?php

/*
 * A person's Gravatar (docs/design.md MEM-13): the person's own switch, `people.use_gravatar`, on for
 * everyone, and the last lookup of each person's picture, `person_gravatars`, one row at most a person: the
 * SHA-256 of the address that was asked, the SHA-256 of the picture kept, null where the service had none,
 * and when it was asked. The picture itself is a stored file the row owns.
 *
 * Like every record table, none has a default but its key and public id, and their references act on
 * nothing (R51): the switch's default fills the rows there are and goes.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the switch and the table of lookups.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE people ADD COLUMN use_gravatar boolean NOT NULL DEFAULT true');
        DB::statement('ALTER TABLE people ALTER COLUMN use_gravatar DROP DEFAULT');

        Schema::create('person_gravatars', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->unique()->constrained('people');
            $table->text('address_hash');
            $table->text('picture_sha256')->nullable();
            $table->timestampTz('checked_at', 6);
            $table->timestampsTz(6);
        });
    }
};

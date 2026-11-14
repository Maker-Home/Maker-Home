<?php

/*
 * The agreements part's records (docs/design.md AGR-1, AGR-2, AGR-3, AGR-8, MEM-6).
 *
 * An agreement (`agreements`) is named by a key an admin chooses, with its name, whether its signatures
 * run out after a number of days (null: never, the default), and the first day from which a membership
 * whose cover begins is held at pending until it is signed (null: it holds none). Its numbered versions
 * (`agreement_versions`) each hold the exact text and the moment the version took effect; a version is
 * never changed once published, and a change of wording is a new version. A signature
 * (`agreement_signatures`) names the version signed, the person it is for, the guardian who signed for a
 * child where one did, where and when it was signed and the name as signed; it is never changed or
 * removed, but for a merge moving the people it names. Whether a person is current is derived from these
 * rows when asked, never stored.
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
     * Make the three tables.
     */
    public function up(): void
    {
        Schema::create('agreements', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('key')->unique();
            $table->text('name');
            $table->date('holds_memberships_from')->nullable();
            $table->integer('signature_lifetime_days')->nullable();
            $table->timestampsTz(6);
        });
        DB::statement('ALTER TABLE agreements ADD CONSTRAINT agreements_lifetime_in_bounds CHECK (signature_lifetime_days IS NULL OR signature_lifetime_days >= 1)');

        Schema::create('agreement_versions', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('agreement_id')->constrained('agreements');
            $table->integer('number');
            $table->text('text');
            $table->timestampTz('takes_effect_at', 6);
            $table->timestampsTz(6);

            $table->unique(['agreement_id', 'number']);
        });
        DB::statement('ALTER TABLE agreement_versions ADD CONSTRAINT agreement_versions_number_in_bounds CHECK (number >= 1)');

        Schema::create('agreement_signatures', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('agreement_version_id')->constrained('agreement_versions');
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('guardian_person_id')->nullable()->constrained('people');
            $table->text('place');
            $table->text('name_as_signed');
            $table->timestampTz('signed_at', 6);
            $table->timestampsTz(6);

            $table->index(['person_id', 'signed_at']);
            $table->index('guardian_person_id');
            $table->index('agreement_version_id');
        });
    }
};

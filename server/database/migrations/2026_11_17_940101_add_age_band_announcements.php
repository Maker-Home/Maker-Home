<?php

/*
 * The claim that a birthday which moves a person into another age band was told ahead (docs/design.md
 * AGE-7): `age_band_announcements`, a working table, so the daily job that tells it tells each change of
 * band once however often it runs.
 *
 * A claim names the person by their public id and the band by the age it starts at, which is the age the
 * person turns. The day is not part of it: a date of birth corrected after the notice tells nobody again
 * of the same band.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of claims.
     */
    public function up(): void
    {
        Schema::create('age_band_announcements', function (Blueprint $table): void {
            $table->id();
            $table->text('subject_id');
            $table->integer('turns');
            $table->timestampTz('announced_at', 6);

            $table->unique(['subject_id', 'turns']);
        });
    }
};

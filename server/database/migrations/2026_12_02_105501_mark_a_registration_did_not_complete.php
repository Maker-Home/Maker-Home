<?php

/*
 * An instructor marks a person who came as Did not complete, with a note for whoever teaches them next
 * (docs/design.md EVT-10). Two nullable columns on `event_registrations`: `not_completed_at`, when it was
 * marked, and `completion_note`, the note. A registration is marked completed or Did not complete, never
 * both, and the note is set exactly where the mark is.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the two columns and their check.
     */
    public function up(): void
    {
        Schema::table('event_registrations', function (Blueprint $table): void {
            $table->timestampTz('not_completed_at', 6)->nullable();
            $table->text('completion_note')->nullable();
        });
        DB::statement('ALTER TABLE event_registrations ADD CONSTRAINT event_registrations_completed_or_not CHECK ((completed_at IS NULL OR not_completed_at IS NULL) AND ((completion_note IS NULL) = (not_completed_at IS NULL)))');
    }
};

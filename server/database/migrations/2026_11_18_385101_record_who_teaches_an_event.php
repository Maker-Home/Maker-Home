<?php

/*
 * Who teaches an event (docs/design.md EVT-11, PRM-15): a row for each instructor of a class, or host of
 * another event, eight at most, set by an admin who manages events. A person is named once on each event.
 * Like every record table, it has no default but its key and public id, and its references act on nothing
 * (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the table of instructors.
     */
    public function up(): void
    {
        Schema::create('event_instructors', function (Blueprint $instructors): void {
            $instructors->id();
            $instructors->text('public_id')->unique();
            $instructors->foreignId('event_id')->constrained('events');
            $instructors->foreignId('person_id')->constrained('people');
            $instructors->timestampsTz(6);

            $instructors->unique(['event_id', 'person_id']);
            $instructors->index('person_id');
        });
    }
};

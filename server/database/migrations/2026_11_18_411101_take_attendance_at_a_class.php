<?php

/*
 * Taking attendance at a class (docs/design.md EVT-9, EVT-10, CERT-3, AGR-6): a check-in of a registration
 * at one of its event's meetings, once for each, with when the person arrived and when they were checked
 * in, which waits for the waiver where they are not current in it, and whether they came late or left
 * early; a registration marked a no-show at a meeting, never also checked in at it; the moment a registration was marked
 * completed, with the certifications its person earned; and the moment an event's attendance was
 * submitted. Like every record table, the new ones have no default but their key and public id, and their
 * references act on nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the check-ins, the no-shows, the completions and the submission.
     */
    public function up(): void
    {
        Schema::table('events', function (Blueprint $events): void {
            $events->timestampTz('attendance_submitted_at', 6)->nullable();
        });
        Schema::table('event_registrations', function (Blueprint $registrations): void {
            $registrations->timestampTz('completed_at', 6)->nullable();
        });
        Schema::create('event_check_ins', function (Blueprint $checkIns): void {
            $checkIns->id();
            $checkIns->text('public_id')->unique();
            $checkIns->foreignId('event_registration_id')->constrained('event_registrations');
            $checkIns->foreignId('event_meeting_id')->constrained('event_meetings');
            $checkIns->timestampTz('arrived_at', 6);
            $checkIns->timestampTz('checked_in_at', 6)->nullable();
            $checkIns->boolean('late');
            $checkIns->boolean('left_early');
            $checkIns->timestampsTz(6);

            $checkIns->unique(['event_registration_id', 'event_meeting_id']);
            $checkIns->index('event_meeting_id');
        });
        Schema::create('event_no_shows', function (Blueprint $noShows): void {
            $noShows->id();
            $noShows->text('public_id')->unique();
            $noShows->foreignId('event_registration_id')->constrained('event_registrations');
            $noShows->foreignId('event_meeting_id')->constrained('event_meetings');
            $noShows->timestampsTz(6);

            $noShows->unique(['event_registration_id', 'event_meeting_id']);
            $noShows->index('event_meeting_id');
        });
        Schema::create('event_registration_certifications', function (Blueprint $earned): void {
            $earned->id();
            $earned->text('public_id')->unique();
            $earned->foreignId('event_registration_id')->constrained('event_registrations');
            $earned->foreignId('certification_id')->constrained('certifications');
            $earned->timestampsTz(6);

            $earned->unique(['event_registration_id', 'certification_id']);
            $earned->index('certification_id');
        });
    }
};

<?php

/*
 * Requests to move or cancel a class (docs/design.md EVT-11, QUE-3): each ask of an instructor's to move a
 * class they teach or to cancel it, `event_change_requests`, a record. A request names its event, who asked,
 * its type, move or cancel, and for a move what is asked: the meetings as they would stand, each with the
 * meeting it moves where it moves one, another area, or both. It keeps the reason, its state, pending,
 * approved, declined or withdrawn, who decided and when, and an admin's words where it was declined. One
 * request of an event is pending at a time, by the database. No column has a default and no foreign key
 * acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of requests to move or cancel a class.
     */
    public function up(): void
    {
        Schema::create('event_change_requests', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('event_id')->constrained('events');
            $table->foreignId('requested_by_person_id')->constrained('people');
            $table->text('type');
            $table->jsonb('meetings')->nullable();
            $table->foreignId('area_id')->nullable()->constrained('areas');
            $table->text('reason');
            $table->text('state');
            $table->foreignId('decided_by_person_id')->nullable()->constrained('people');
            $table->timestampTz('decided_at', 6)->nullable();
            $table->text('decline_reason')->nullable();
            $table->timestampsTz(6);

            $table->index('event_id');
            $table->index('requested_by_person_id');
            $table->index('decided_by_person_id');
            $table->index('area_id');
        });
        DB::statement("ALTER TABLE event_change_requests ADD CONSTRAINT event_change_requests_type_known CHECK (type IN ('move', 'cancel'))");
        DB::statement("ALTER TABLE event_change_requests ADD CONSTRAINT event_change_requests_state_known CHECK (state IN ('pending', 'approved', 'declined', 'withdrawn'))");
        DB::statement("ALTER TABLE event_change_requests ADD CONSTRAINT event_change_requests_what_is_asked CHECK ((type = 'cancel' AND meetings IS NULL AND area_id IS NULL) OR (type = 'move' AND (meetings IS NOT NULL OR area_id IS NOT NULL)))");
        DB::statement("ALTER TABLE event_change_requests ADD CONSTRAINT event_change_requests_decided_whole CHECK ((state = 'pending') = (decided_at IS NULL) AND (decided_by_person_id IS NULL OR decided_at IS NOT NULL))");
        DB::statement("ALTER TABLE event_change_requests ADD CONSTRAINT event_change_requests_decline_reason CHECK ((state = 'declined') = (decline_reason IS NOT NULL))");
        DB::statement("CREATE UNIQUE INDEX event_change_requests_one_pending ON event_change_requests (event_id) WHERE state = 'pending'");
    }
};

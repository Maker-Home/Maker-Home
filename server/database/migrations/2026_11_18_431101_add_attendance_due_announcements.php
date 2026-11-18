<?php

/*
 * Which events were announced as having their attendance due (docs/design.md EVT-24):
 * `attendance_due_announcements`, a working table, so the job that tells an event's instructors that its
 * attendance is due tells of each event once however often it runs. A claim names the event, when it was
 * written, and whether the event was passed over rather than told.
 *
 * Attendance was never submitted before it could be, so every event that has already ended when this
 * runs is passed over: one statement writes a row for each, marked `passed_over`, and such an event is
 * never due, told of, or in the queue. An event that ends afterwards is chased as any other. A row the
 * job writes is not passed over. Whether attendance is due is otherwise never read from here (P6).
 *
 * The job reads only events that take registrations here, are published, are not canceled and whose
 * attendance is not submitted, by a partial index, so an event whose attendance was submitted or that
 * was canceled is never read again.
 */

declare(strict_types=1);

use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of claims, pass over every event already ended, and make the index of the events that
     * may come due.
     */
    public function up(): void
    {
        Schema::create('attendance_due_announcements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->unique()->constrained('events');
            $table->timestampTz('announced_at', 6);
            $table->boolean('passed_over');
        });
        $now = CarbonImmutable::now()->utc()->format('Y-m-d H:i:s.uP');
        app(WorkingStore::class)->statement(
            WorkingTable::AttendanceDueAnnouncements,
            'INSERT INTO attendance_due_announcements (event_id, announced_at, passed_over) '
            .'SELECT event_meetings.event_id, ?::timestamptz, true FROM event_meetings GROUP BY event_meetings.event_id HAVING max(event_meetings.ends_at) <= ?::timestamptz',
            [$now, $now],
        );
        DB::statement("CREATE INDEX events_attendance_may_come_due ON events (id) WHERE registration = 'here' AND published_at IS NOT NULL AND canceled_at IS NULL AND attendance_submitted_at IS NULL");
    }
};

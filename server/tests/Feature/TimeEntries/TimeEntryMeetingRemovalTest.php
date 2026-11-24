<?php

declare(strict_types=1);

namespace Tests\Feature\TimeEntries;

use App\Contracts\EventGround\ClassTimes;
use App\Enums\Catalogue\Permission;
use App\Models\Areas\Area;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\TimeEntries\EventTimeEntry;
use App\Services\Audit\MigrationWindow;
use App\Services\TimeEntries\TimeEntriesTable;
use App\Services\TimeEntries\TimeEntryMeetingRemoval;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a meeting's time entries do when the meeting is removed or moved (docs/design.md INS-2, EVT-15,
 * EVT-11): a meeting an admin removes takes its entries with it, each removal kept in the audit trail with
 * the times it had, and the other meetings' entries stand; a meeting moved to another start loses its
 * entries the same way, by an admin, by its instructor while nobody is signed up, or by an approved request
 * to move, so Start class is pressed again on the new day and counts from there; a meeting whose start
 * stays keeps its entry; and an instructor's request to move a class that drops a meeting, made at once,
 * removes that meeting's entries as an admin's own change does. While the migration that adds the table is pending, a meeting is removed
 * as before.
 */
final class TimeEntryMeetingRemovalTest extends TimeEntriesTestCase
{
    public function test_a_meeting_an_admin_removes_takes_its_entries_with_it_and_the_trail_keeps_their_times(): void
    {
        [$event, $teacher, $first, $second] = $this->pressedOnTheFirst();
        $removed = $this->stored(EventTimeEntry::class)->where('meeting_id', $first->id)->sole();
        $this->correct($second, $teacher, ['startedAt' => self::iso($second->starts_at), 'stoppedAt' => self::iso($second->ends_at), 'reason' => 'Entered from the sign-in sheet.'], $this->treasurer()[1])->assertStatus(200);

        $this->setMeetings($event, [['id' => $second->public_id, 'startsAt' => self::iso($second->starts_at), 'endsAt' => self::iso($second->ends_at)]])->assertStatus(200);

        $this->assertNull($this->stored(EventMeeting::class)->whereKey($first->id)->first());
        $this->assertSame(0, $this->stored(EventTimeEntry::class)->where('meeting_id', $first->id)->count());
        $this->assertSame(1, $this->stored(EventTimeEntry::class)->where('meeting_id', $second->id)->where('person_id', $teacher->id)->count(), 'The other meeting\'s entry stands.');
        $audit = DB::table('audit_entries')->where('record_public_id', $removed->public_id)->where('action', 'deleted')->sole();
        $changes = array_column(json_decode((string) $audit->changes, true, 8, JSON_THROW_ON_ERROR), null, 'field');
        $this->assertNotNull($removed->started_at);
        $this->assertSame(self::iso($removed->started_at), self::iso(new \DateTimeImmutable((string) $changes['startedAt']['before'])));
        $this->travelBack();
    }

    public function test_a_meeting_moved_a_week_on_loses_its_start_and_start_class_counts_from_the_new_press(): void
    {
        [$event, $teacher] = $this->taughtClass(3);
        $meeting = $this->meetings($event)[0];
        $this->travelTo($meeting->starts_at->subMinutes(10));
        $this->start($meeting, $teacher, $this->signedIn(person: $teacher)[1])->assertStatus(200);
        $removed = $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->sole();
        $later = $meeting->starts_at->addWeek();

        $this->setMeetings($event, [['id' => $meeting->public_id, 'startsAt' => self::iso($later), 'endsAt' => self::iso($meeting->ends_at->addWeek())]])->assertStatus(200);

        $this->assertSame(0, $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->count(), 'No start stands for the old time.');
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $removed->public_id)->where('action', 'deleted')->count(), 'Removed through the audit path.');
        $this->travelTo($later->addMinutes(5));
        $this->start($meeting, $teacher, $this->signedIn(person: $teacher)[1])->assertStatus(200)->assertJsonPath('startedAt', self::iso($later->addMinutes(5)));
        $moved = $this->stored(Event::class)->whereKey($event->id)->sole();
        $this->assertSame([$teacher->id => (int) ($meeting->ends_at->getTimestamp() - $meeting->starts_at->getTimestamp()) - 300], $this->app->make(ClassTimes::class)->secondsTaught($moved, [$teacher->id]), 'Counted from the new press to the scheduled end.');
        $this->travelBack();
    }

    public function test_a_meeting_whose_end_alone_moves_keeps_its_entry(): void
    {
        [$event, , $first, $second] = $this->pressedOnTheFirst();
        $entry = $this->stored(EventTimeEntry::class)->where('meeting_id', $first->id)->sole();

        $this->setMeetings($event, [
            ['id' => $first->public_id, 'startsAt' => self::iso($first->starts_at), 'endsAt' => self::iso($first->ends_at->addHour())],
            ['id' => $second->public_id, 'startsAt' => self::iso($second->starts_at), 'endsAt' => self::iso($second->ends_at)],
        ])->assertStatus(200);

        $kept = $this->stored(EventTimeEntry::class)->where('meeting_id', $first->id)->sole();
        $this->assertNotNull($entry->started_at);
        $this->assertNotNull($kept->started_at);
        $this->assertSame([$entry->id, self::iso($entry->started_at)], [$kept->id, self::iso($kept->started_at)]);
        $this->travelBack();
    }

    public function test_an_instructors_own_move_of_a_meeting_while_nobody_is_signed_up_removes_its_entries(): void
    {
        [$event, $teacher, $first, $second] = $this->pressedOnTheFirst();
        [, $asTeacher] = $this->signedIn(person: $teacher);

        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/changeRequests', ['type' => 'move', 'reason' => 'I am away that week.', 'meetings' => [
            ['id' => $first->public_id, 'startsAt' => self::iso($first->starts_at->addDay()), 'endsAt' => self::iso($first->ends_at->addDay())],
            ['id' => $second->public_id, 'startsAt' => self::iso($second->starts_at), 'endsAt' => self::iso($second->ends_at)],
        ]], $asTeacher)->assertStatus(201)->assertJsonPath('automatic', true);

        $this->assertSame(0, $this->stored(EventTimeEntry::class)->where('meeting_id', $first->id)->count());
        $this->travelBack();
    }

    public function test_an_approved_request_to_move_a_meeting_removes_its_entries(): void
    {
        [$event, $teacher, $first, $second] = $this->pressedOnTheFirst();
        $this->registered($event);
        [, $asTeacher] = $this->signedIn(person: $teacher);
        $id = (string) $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/changeRequests', ['type' => 'move', 'reason' => 'I am away that week.', 'meetings' => [
            ['id' => $first->public_id, 'startsAt' => self::iso($first->starts_at->addDay()), 'endsAt' => self::iso($first->ends_at->addDay())],
            ['id' => $second->public_id, 'startsAt' => self::iso($second->starts_at), 'endsAt' => self::iso($second->ends_at)],
        ]], $asTeacher)->assertStatus(201)->assertJsonPath('automatic', false)->json('id');
        $this->assertSame(1, $this->stored(EventTimeEntry::class)->where('meeting_id', $first->id)->count(), 'A request waiting changes nothing.');
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->callOperationFromRead('POST', '/api/v1/eventChangeRequests/'.$id.'/approve', [], $admin)->assertStatus(200)->assertJsonPath('state', 'approved');

        $this->assertSame(0, $this->stored(EventTimeEntry::class)->where('meeting_id', $first->id)->count());
        $this->travelBack();
    }

    public function test_an_instructors_own_move_that_drops_a_meeting_removes_its_entries(): void
    {
        [$event, $teacher, $first, $second] = $this->pressedOnTheFirst();
        [, $asTeacher] = $this->signedIn(person: $teacher);
        $asked = $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/changeRequests', ['type' => 'move', 'reason' => 'One evening is enough.', 'meetings' => [
            ['id' => $second->public_id, 'startsAt' => self::iso($second->starts_at), 'endsAt' => self::iso($second->ends_at)],
        ]], $asTeacher)->assertStatus(201);

        // Nobody is signed up for the class, so the move is made at once, by what an approval calls (EVT-11).
        $asked->assertJsonPath('automatic', true);

        $this->assertNull($this->stored(EventMeeting::class)->whereKey($first->id)->first());
        $this->assertSame(0, $this->stored(EventTimeEntry::class)->where('meeting_id', $first->id)->count());
        $this->travelBack();
    }

    public function test_while_the_migration_is_pending_a_meeting_is_removed_as_before(): void
    {
        [$event] = $this->taughtClass(3, 2);
        [$first] = $this->meetings($event);
        $window = $this->app->make(MigrationWindow::class);

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('DROP TABLE event_time_entries');
            });
            $removal = new TimeEntryMeetingRemoval(new TimeEntriesTable($this->app->make(ConnectionResolverInterface::class)));

            $removal->removing($first->id);
            $this->assertFalse(Schema::hasTable('event_time_entries'), 'Nothing asked of a table that is not there.');
        } finally {
            DB::rollBack();
        }
        $this->assertTrue($this->app->make(TimeEntriesTable::class)->isThere(), 'The table is there once its migration is applied.');
    }

    /**
     * A class of two meetings, its instructor, and Start class pressed at the first half an hour before it
     * starts, as it is taken without a word; the clock is left there.
     *
     * @return array{0: Event, 1: Person, 2: EventMeeting, 3: EventMeeting}
     */
    private function pressedOnTheFirst(): array
    {
        [$event, $teacher] = $this->taughtClass(3, 2);
        [$first, $second] = $this->meetings($event);
        $this->travelTo($first->starts_at->subMinutes(30));
        $this->start($first, $teacher, $this->signedIn(person: $teacher)[1])->assertStatus(200);

        return [$event, $teacher, $first, $second];
    }

    /**
     * Set a class's meetings as an admin who manages events.
     *
     * @param  Event  $event  The class.
     * @param  list<array<string, string>>  $meetings  Every meeting it has from now.
     * @return TestResponse<Response>
     */
    private function setMeetings(Event $event, array $meetings): TestResponse
    {
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit]);

        return $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/meetings', ['meetings' => $meetings, 'place' => ['type' => 'area', 'areaId' => $this->stored(Area::class)->whereKey($event->area_id)->sole()->public_id], 'reason' => 'The schedule changed.'], $admin);
    }
}

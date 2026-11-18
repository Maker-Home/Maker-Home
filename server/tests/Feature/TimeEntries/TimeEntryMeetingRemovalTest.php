<?php

declare(strict_types=1);

namespace Tests\Feature\TimeEntries;

use App\Enums\Catalogue\Permission;
use App\Models\Areas\Area;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\TimeEntries\EventTimeEntry;
use App\Services\Audit\MigrationWindow;
use App\Services\Events\EventDays;
use App\Services\TimeEntries\TimeEntriesTable;
use App\Services\TimeEntries\TimeEntryMeetingRemoval;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a meeting's time entries do when the meeting is removed or moved (docs/design.md INS-2, EVT-15,
 * EVT-11): a meeting an admin removes takes its entries with it, each removal kept in the audit trail with
 * the times it had, and the other meetings' entries stand; a meeting moved keeps its entry; and an
 * instructor's request to move a class that drops a meeting, once approved, removes that meeting's entries
 * as an admin's own change does. While the migration that adds the table is pending, a meeting is removed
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

    public function test_a_meeting_moved_keeps_its_entry(): void
    {
        [$event, , $first, $second] = $this->pressedOnTheFirst();
        $entry = $this->stored(EventTimeEntry::class)->where('meeting_id', $first->id)->sole();

        $this->setMeetings($event, [
            ['id' => $first->public_id, 'startsAt' => self::iso($first->starts_at->addHour()), 'endsAt' => self::iso($first->ends_at->addHour())],
            ['id' => $second->public_id, 'startsAt' => self::iso($second->starts_at), 'endsAt' => self::iso($second->ends_at)],
        ])->assertStatus(200);

        $kept = $this->stored(EventTimeEntry::class)->where('meeting_id', $first->id)->sole();
        $this->assertNotNull($entry->started_at);
        $this->assertNotNull($kept->started_at);
        $this->assertSame([$entry->id, self::iso($entry->started_at)], [$kept->id, self::iso($kept->started_at)]);
        $this->travelBack();
    }

    public function test_an_approved_request_that_drops_a_meeting_removes_its_entries(): void
    {
        [$event, $teacher, $first, $second] = $this->pressedOnTheFirst();
        [, $asTeacher] = $this->signedIn(person: $teacher);
        $asked = $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/changeRequests', ['type' => 'move', 'reason' => 'One evening is enough.', 'meetings' => [
            ['id' => $second->public_id, 'startsAt' => self::iso($second->starts_at), 'endsAt' => self::iso($second->ends_at)],
        ]], $asTeacher)->assertStatus(201);
        [, $admin] = $this->signedIn([Permission::EventsEventManage, Permission::EventsEventViewAll, Permission::MembersPersonView]);

        $this->callOperation('POST', '/api/v1/eventChangeRequests/'.$asked->json('id').'/approval', [], $admin)->assertStatus(200);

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
            $removal = new TimeEntryMeetingRemoval(new TimeEntriesTable(DB::connection()));

            $removal->removing($first->id);
            $this->assertFalse(Schema::hasTable('event_time_entries'), 'Nothing asked of a table that is not there.');
        } finally {
            DB::rollBack();
        }
        $this->assertTrue($this->app->make(TimeEntriesTable::class)->isThere(), 'The table is there once its migration is applied.');
    }

    /**
     * A class of two meetings, its instructor, and Start class pressed at the first on the start of its day,
     * before it starts; the clock is left there.
     *
     * @return array{0: Event, 1: Person, 2: EventMeeting, 3: EventMeeting}
     */
    private function pressedOnTheFirst(): array
    {
        [$event, $teacher] = $this->taughtClass(3, 2);
        [$first, $second] = $this->meetings($event);
        $days = $this->app->make(EventDays::class);
        $this->travelTo($days->startOf($days->dayOf($first->starts_at)));
        $this->press('start', $first, $teacher, $this->signedIn(person: $teacher)[1])->assertStatus(200);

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
        [, $admin] = $this->signedIn([Permission::EventsEventManage]);

        return $this->callOperation('PUT', '/api/v1/events/'.$event->public_id.'/meetings', ['meetings' => $meetings, 'place' => ['type' => 'area', 'areaId' => $this->stored(Area::class)->whereKey($event->area_id)->sole()->public_id], 'reason' => 'The schedule changed.'], $admin);
    }
}

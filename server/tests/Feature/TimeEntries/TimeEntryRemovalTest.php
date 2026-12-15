<?php

declare(strict_types=1);

namespace Tests\Feature\TimeEntries;

use App\Contracts\Events\ClassTimes;
use App\Enums\Catalogue\Area as PermissionArea;
use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\TimeEntries\EventTimeEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a class's time entries do when the class is moved (docs/design.md INS-2, EVT-11): a class given
 * another start loses its entries, each removal kept in the audit trail with the times it had, by an admin
 * or by an approved request to move, so Start class is pressed again on the new day and counts from there;
 * a class whose start stays keeps its entries.
 */
final class TimeEntryRemovalTest extends TimeEntriesTestCase
{
    public function test_a_class_moved_a_week_on_loses_its_start_and_start_class_counts_from_the_new_press(): void
    {
        [$event, $teacher] = $this->pressed();
        $removed = $this->stored(EventTimeEntry::class)->where('event_id', $event->id)->sole();
        $later = $event->starts_at->addWeek();

        $this->moved($event, ['startsAt' => self::iso($later), 'endsAt' => self::iso($event->ends_at->addWeek())])->assertStatus(200);

        $this->assertSame(0, $this->stored(EventTimeEntry::class)->where('event_id', $event->id)->count(), 'No start stands for the old time.');
        $audit = DB::table('audit_entries')->where('record_public_id', $removed->public_id)->where('action', 'deleted')->sole();
        $changes = array_column(json_decode((string) $audit->changes, true, 8, JSON_THROW_ON_ERROR), null, 'field');
        $this->assertNotNull($removed->started_at);
        $this->assertSame(self::iso($removed->started_at), self::iso(new \DateTimeImmutable((string) $changes['startedAt']['before'])), 'The trail keeps the time it had.');
        $this->travelTo($later->addMinutes(5));
        $this->start($event, $teacher, $this->signedIn(person: $teacher)[1])->assertStatus(200)->assertJsonPath('startedAt', self::iso($later->addMinutes(5)));
        $moved = $this->stored(Event::class)->whereKey($event->id)->sole();
        $this->assertSame([$teacher->id => (int) ($event->ends_at->getTimestamp() - $event->starts_at->getTimestamp()) - 300], $this->app->make(ClassTimes::class)->getSecondsTaught($moved, [$teacher->id]), 'Counted from the new press to the scheduled end.');
        $this->travelBack();
    }

    public function test_a_class_whose_end_alone_moves_keeps_its_entry(): void
    {
        [$event] = $this->pressed();
        $entry = $this->stored(EventTimeEntry::class)->where('event_id', $event->id)->sole();

        $this->moved($event, ['endsAt' => self::iso($event->ends_at->addHour())])->assertStatus(200);

        $this->assertSame($entry->id, $this->stored(EventTimeEntry::class)->where('event_id', $event->id)->sole()->id);
        $this->travelBack();
    }

    public function test_an_approved_request_to_move_a_class_removes_its_entries(): void
    {
        [$event, $teacher] = $this->pressed();
        $this->registered($event);
        [, $asTeacher] = $this->signedIn(person: $teacher);
        $id = (string) $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/changeRequests', ['type' => 'move', 'reason' => 'I am away that week.', ...$this->inEventArea($event, [
            'startsAt' => self::iso($event->starts_at->addDay()), 'endsAt' => self::iso($event->ends_at->addDay()),
        ])], $asTeacher)->assertStatus(201)->assertJsonPath('automatic', false)->json('id');
        $this->assertSame(1, $this->stored(EventTimeEntry::class)->where('event_id', $event->id)->count(), 'A request waiting changes nothing.');
        [, $admin] = $this->signedIn([...self::everyPermissionOf([PermissionArea::Events]), Permission::MembersPersonView]);

        $this->callOperationFromRead('POST', '/api/v1/eventChangeRequests/'.$id.'/approve', [], $admin)->assertStatus(200)->assertJsonPath('state', 'approved');

        $this->assertSame(0, $this->stored(EventTimeEntry::class)->where('event_id', $event->id)->count());
        $this->travelBack();
    }

    /**
     * A timed class whose instructor pressed Start class ten minutes before it starts, the clock left there.
     *
     * @return array{0: Event, 1: Person}
     */
    private function pressed(): array
    {
        [$event, $teacher] = $this->taughtClass(3);
        $this->travelTo($event->starts_at->subMinutes(10));
        $this->start($event, $teacher, $this->signedIn(person: $teacher)[1])->assertStatus(200);

        return [$event, $teacher];
    }

    /**
     * Change a class's times as an admin who runs events.
     *
     * @param  Event  $event  The class.
     * @param  array<string, string>  $times  Its start, its end or both, as sent.
     * @return TestResponse<Response>
     */
    private function moved(Event $event, array $times): TestResponse
    {
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit]);

        return $this->callOperationFromRead('PATCH', '/api/v1/events/'.$event->public_id, [...$times, 'reason' => 'The schedule changed.'], $admin);
    }
}

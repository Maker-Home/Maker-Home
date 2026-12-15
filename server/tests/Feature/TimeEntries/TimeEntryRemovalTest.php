<?php

declare(strict_types=1);

namespace Tests\Feature\TimeEntries;

use App\Contracts\Sessions\TaughtTimes;
use App\Enums\Catalogue\Area as PermissionArea;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Models\TimeEntries\TimeEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a session's time entries do when the session is moved (docs/design.md INS-2, EVT-11): a class given
 * another start loses its entries, each removal kept in the audit trail with the times it had, by an admin
 * or by an approved request to move, so Start session is pressed again on the new day and counts from there;
 * a class whose start stays keeps its entries.
 */
final class TimeEntryRemovalTest extends TimeEntriesTestCase
{
    public function test_a_class_moved_a_week_on_loses_its_start_and_start_class_counts_from_the_new_press(): void
    {
        [$session, $teacher] = $this->pressed();
        $removed = $this->stored(TimeEntry::class)->where('session_id', $session->id)->sole();
        $later = $session->starts_at->addWeek();

        $this->moved($session, ['startsAt' => self::iso($later), 'endsAt' => self::iso($session->ends_at->addWeek())])->assertStatus(200);

        $this->assertSame(0, $this->stored(TimeEntry::class)->where('session_id', $session->id)->count(), 'No start stands for the old time.');
        $audit = DB::table('audit_entries')->where('record_public_id', $removed->public_id)->where('action', 'deleted')->sole();
        $changes = array_column(json_decode((string) $audit->changes, true, 8, JSON_THROW_ON_ERROR), null, 'field');
        $this->assertNotNull($removed->started_at);
        $this->assertSame(self::iso($removed->started_at), self::iso(new \DateTimeImmutable((string) $changes['startedAt']['before'])), 'The trail keeps the time it had.');
        $this->travelTo($later->addMinutes(5));
        $this->start($session, $teacher, $this->signedIn(person: $teacher)[1])->assertStatus(200)->assertJsonPath('startedAt', self::iso($later->addMinutes(5)));
        $moved = $this->stored(Session::class)->whereKey($session->id)->sole();
        $this->assertSame([$teacher->id => (int) ($session->ends_at->getTimestamp() - $session->starts_at->getTimestamp()) - 300], $this->app->make(TaughtTimes::class)->getSecondsTaught($moved, [$teacher->id]), 'Counted from the new press to the scheduled end.');
        $this->travelBack();
    }

    public function test_a_class_whose_end_alone_moves_keeps_its_entry(): void
    {
        [$session] = $this->pressed();
        $entry = $this->stored(TimeEntry::class)->where('session_id', $session->id)->sole();

        $this->moved($session, ['endsAt' => self::iso($session->ends_at->addHour())])->assertStatus(200);

        $this->assertSame($entry->id, $this->stored(TimeEntry::class)->where('session_id', $session->id)->sole()->id);
        $this->travelBack();
    }

    public function test_an_approved_request_to_move_a_class_removes_its_entries(): void
    {
        [$session, $teacher] = $this->pressed();
        $this->registered($session);
        [, $asTeacher] = $this->signedIn(person: $teacher);
        $id = (string) $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/changeRequests', ['type' => 'move', 'reason' => 'I am away that week.', ...$this->inSessionArea($session, [
            'startsAt' => self::iso($session->starts_at->addDay()), 'endsAt' => self::iso($session->ends_at->addDay()),
        ])], $asTeacher)->assertStatus(201)->assertJsonPath('automatic', false)->json('id');
        $this->assertSame(1, $this->stored(TimeEntry::class)->where('session_id', $session->id)->count(), 'A request waiting changes nothing.');
        [, $admin] = $this->signedIn([...self::everyPermissionOf([PermissionArea::Events]), Permission::MembersPersonView]);

        $this->callOperationFromRead('POST', '/api/v1/sessionChangeRequests/'.$id.'/approve', [], $admin)->assertStatus(200)->assertJsonPath('state', 'approved');

        $this->assertSame(0, $this->stored(TimeEntry::class)->where('session_id', $session->id)->count());
        $this->travelBack();
    }

    /**
     * A timed session whose instructor pressed Start session ten minutes before it starts, the clock left there.
     *
     * @return array{0: Session, 1: Person}
     */
    private function pressed(): array
    {
        [$session, $teacher] = $this->taughtClass(3);
        $this->travelTo($session->starts_at->subMinutes(10));
        $this->start($session, $teacher, $this->signedIn(person: $teacher)[1])->assertStatus(200);

        return [$session, $teacher];
    }

    /**
     * Change a session's times as an admin who runs events.
     *
     * @param  Session  $session  The class.
     * @param  array<string, string>  $times  Its start, its end or both, as sent.
     * @return TestResponse<Response>
     */
    private function moved(Session $session, array $times): TestResponse
    {
        [, $admin] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit]);

        return $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, [...$times, 'reason' => 'The schedule changed.'], $admin);
    }
}

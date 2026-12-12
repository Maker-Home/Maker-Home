<?php

declare(strict_types=1);

namespace Tests\Feature\TimeEntries;

use App\Contracts\Events\ClassTimes;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\TimeEntries\EventTimeEntry;
use App\Services\Audit\MigrationWindow;
use App\Services\Events\EventDays;
use App\Services\Events\EventRepository;
use App\Services\InstructorPay\PayArrangements;
use App\Services\TimeEntries\TimeEntries;
use App\Services\TimeEntries\TimeEntriesTable;
use App\Services\TimeEntries\TimeEntryClassEnding;
use App\Services\TimeEntries\TimeEntryReferenceHolder;
use App\Services\TimeEntries\TimeEntryResources;
use App\Support\Api\PageRequest;
use App\Support\Events\EventsSettings;
use App\Support\People\PersonMerge;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * What Start class, End class, the submission of attendance, the correction and the list do (docs/design.md INS-1,
 * INS-2, POR-12, EVT-11, MEM-14): only a class paid by the hours taught is timed, and one that is not is
 * not started, lists nothing, has no time to correct and records none at its submission; Start class is
 * taken without a word from the organization's minutes before the meeting starts, warned of earlier and
 * taken once confirmed, or refused earlier where the organization says so, and End class from the start
 * of the meeting's day, each until attendance is submitted and for twelve hours after the scheduled
 * start, at the server's moment, once; submitting the attendance records its moment as the stop
 * of each instructor who started, at each meeting whose times are still taken, and a submission refused
 * records nothing; a correction sets both times with a reason at any time, and the audit trail keeps the
 * times before and after; the list holds every instructor at every meeting, a stored row or not, and the
 * entry of a person since taken off, in a fixed number of statements; a merge carries an entry; and the
 * record passes the audit census.
 */
final class TimeEntryOperationsTest extends TimeEntriesTestCase
{
    public function test_a_start_is_taken_from_an_hour_before_once_warned_of_earlier_and_refused_twelve_hours_after_the_start(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $meeting = $this->meetings($event)[0];
        $days = $this->app->make(EventDays::class);
        $from = $meeting->starts_at->subMinutes(EventsSettings::DEFAULT_EARLY_CHECK_IN_MINUTES);
        $starts = $days->local($meeting->starts_at);

        $this->travelTo($from->subSecond());
        [, $as] = $this->signedIn(person: $teacher);
        $this->start($meeting, $teacher, $as)->assertStatus(409)->assertJsonPath('error.code', 'tooEarly')
            ->assertJsonPath('error.message', 'This class starts '.$starts->format('l, F j').' at '.$starts->format('g:i a').'. Start it anyway?');
        $this->start($meeting, $teacher, $as, false)->assertStatus(409)->assertJsonPath('error.code', 'tooEarly');
        $this->assertSame(0, $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->count(), 'No row is made before a press is taken.');
        $this->start($meeting, $teacher, $as, true)->assertStatus(200)->assertJsonPath('startedAt', self::iso($from->subSecond()));

        [$other, $otherTeacher] = $this->taughtClass();
        $otherMeeting = $this->meetings($other)[0];
        $this->travelTo($otherMeeting->starts_at->subMinutes(EventsSettings::DEFAULT_EARLY_CHECK_IN_MINUTES));
        [, $asOther] = $this->signedIn(person: $otherTeacher);
        $this->start($otherMeeting, $otherTeacher, $asOther)->assertStatus(200)->assertJsonPath('startedAt', self::iso($otherMeeting->starts_at->subMinutes(EventsSettings::DEFAULT_EARLY_CHECK_IN_MINUTES)))
            ->assertJsonPath('scheduledStartsAt', self::iso($otherMeeting->starts_at))->assertJsonPath('scheduledEndsAt', self::iso($otherMeeting->ends_at));
        $this->travelTo($otherMeeting->starts_at);
        [, $asOther] = $this->signedIn(person: $otherTeacher);
        $this->start($otherMeeting, $otherTeacher, $asOther)->assertStatus(200)->assertJsonPath('startedAt', self::iso($otherMeeting->starts_at->subMinutes(EventsSettings::DEFAULT_EARLY_CHECK_IN_MINUTES)));
        $this->assertSame(1, $this->stored(EventTimeEntry::class)->where('meeting_id', $otherMeeting->id)->count(), 'A repeat changes nothing.');

        $this->travelTo($meeting->starts_at->addHours(12)->addMinute());
        [, $as] = $this->signedIn(person: $teacher);
        $this->start($meeting, $teacher, $as, true)->assertStatus(422)->assertJsonPath('error.code', 'notTeachingTime')
            ->assertJsonPath('error.message', 'You can\'t start a class more than 12 hours after its start time. An admin who manages money can correct the times.');
        $this->travelBack();
    }

    public function test_where_an_early_start_is_refused_outright_it_is_refused_whatever_it_carries_and_the_minutes_are_the_settings(): void
    {
        $this->settings->set(EventsSettings::EARLY_CHECK_IN_REFUSED, true);
        $this->settings->set(EventsSettings::EARLY_CHECK_IN_MINUTES, 15);
        [$event, $teacher] = $this->taughtClass();
        $meeting = $this->meetings($event)[0];
        $days = $this->app->make(EventDays::class);
        $from = $days->local($meeting->starts_at->subMinutes(15));

        $this->travelTo($meeting->starts_at->subMinutes(15)->subSecond());
        [, $as] = $this->signedIn(person: $teacher);
        $this->start($meeting, $teacher, $as, true)->assertStatus(422)->assertJsonPath('error.code', 'notTeachingTime')
            ->assertJsonPath('error.message', 'You can\'t start this class until '.$from->format('g:i a').' on '.$from->format('l, F j').'.');
        $this->start($meeting, $teacher, $as)->assertStatus(422)->assertJsonPath('error.code', 'notTeachingTime');
        $this->assertSame(0, $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->count());

        $this->travelTo($meeting->starts_at->subMinutes(15));
        [, $as] = $this->signedIn(person: $teacher);
        $this->start($meeting, $teacher, $as)->assertStatus(200);
        $this->travelBack();
    }

    public function test_end_class_records_the_stop_once_and_is_refused_twelve_hours_after_the_start(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $meeting = $this->meetings($event)[0];
        $this->travelTo($meeting->starts_at);
        $this->start($meeting, $teacher, $this->signedIn(person: $teacher)[1])->assertStatus(200);
        $this->travelTo($meeting->ends_at);
        [, $as] = $this->signedIn(person: $teacher);

        $this->end($meeting, $teacher, $as)->assertStatus(200)->assertJsonPath('startedAt', self::iso($meeting->starts_at))->assertJsonPath('stoppedAt', self::iso($meeting->ends_at));
        $this->travelTo($meeting->ends_at->addMinutes(5));
        $this->end($meeting, $teacher, $as)->assertStatus(200)->assertJsonPath('stoppedAt', self::iso($meeting->ends_at));

        [$late, $lateTeacher] = $this->taughtClass(4);
        $lateMeeting = $this->meetings($late)[0];
        $this->travelTo($lateMeeting->starts_at->addHours(12)->addMinute());
        $this->end($lateMeeting, $lateTeacher, $this->signedIn(person: $lateTeacher)[1])->assertStatus(422)->assertJsonPath('error.code', 'notTeachingTime')
            ->assertJsonPath('error.message', 'You can\'t end a class more than 12 hours after its start time. An admin who manages money can correct the times.');
        $this->assertSame(0, $this->stored(EventTimeEntry::class)->where('meeting_id', $lateMeeting->id)->count());
        $this->travelBack();
    }

    public function test_a_class_of_three_meetings_ended_meeting_by_meeting_then_submitted_keeps_each_stop_as_pressed(): void
    {
        [$event, $teacher] = $this->taughtClass(3, 3);
        [$first, $second, $third] = $this->meetings($event);
        foreach ([$first, $second] as $meeting) {
            $this->travelTo($meeting->starts_at);
            $this->start($meeting, $teacher, $this->signedIn(person: $teacher)[1])->assertStatus(200);
            $this->travelTo($meeting->ends_at->addMinutes(3));
            $this->end($meeting, $teacher, $this->signedIn(person: $teacher)[1])->assertStatus(200);
        }
        $this->travelTo($third->starts_at);
        $this->start($third, $teacher, $this->signedIn(person: $teacher)[1])->assertStatus(200);
        $this->travelTo($third->ends_at->addMinutes(9));

        $this->submit($event, $this->signedIn(person: $teacher)[1])->assertStatus(200);

        $stops = [];
        foreach ([$first, $second, $third] as $meeting) {
            $stopped = $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->sole()->stopped_at;
            $this->assertNotNull($stopped);
            $stops[] = self::iso($stopped);
        }
        $this->assertSame([self::iso($first->ends_at->addMinutes(3)), self::iso($second->ends_at->addMinutes(3)), self::iso($third->ends_at->addMinutes(9))], $stops, 'The first two as pressed, the last by the submitting.');
        $this->travelBack();
    }

    public function test_submitting_after_end_class_at_the_last_meeting_leaves_the_stop_as_pressed(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $meeting = $this->meetings($event)[0];
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $this->start($meeting, $teacher, $as)->assertStatus(200);
        $this->travelTo($meeting->starts_at->addHour());
        $this->end($meeting, $teacher, $as)->assertStatus(200);
        $this->travelTo($meeting->starts_at->addHours(2));

        $this->submit($event, $this->signedIn(person: $teacher)[1])->assertStatus(200);

        $stopped = $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->sole()->stopped_at;
        $this->assertNotNull($stopped);
        $this->assertSame(self::iso($meeting->starts_at->addHour()), self::iso($stopped));
        $this->travelBack();
    }

    public function test_a_class_that_is_not_timed_is_not_started_lists_nothing_and_its_times_are_not_found(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $meeting = $this->meetings($event)[0];
        $this->travelTo($meeting->starts_at->addMinutes(30));
        [, $as] = $this->signedIn(person: $teacher);
        [, $asTreasurer] = $this->treasurer();
        // A time recorded while the class was timed stays stored, and is shown nowhere.
        $this->start($meeting, $teacher, $as)->assertStatus(200);
        $this->assertTrue($this->app->make(PayArrangements::class)->clearForEvent($event));

        $this->start($meeting, $teacher, $as)->assertStatus(422)->assertJsonPath('error.code', 'notTeachingTime')
            ->assertJsonPath('error.message', 'This class isn\'t timed, so there is nothing to start.');
        $this->end($meeting, $teacher, $as)->assertStatus(422)->assertJsonPath('error.code', 'notTeachingTime')
            ->assertJsonPath('error.message', 'This class isn\'t timed, so there is nothing to end.');
        $this->listed($event, $as)->assertStatus(200)->assertJsonCount(0, 'items');
        $this->listed($event, $asTreasurer)->assertStatus(200)->assertJsonCount(0, 'items');
        $this->answered($this->correct($meeting, $teacher, ['startedAt' => self::iso($meeting->starts_at), 'stoppedAt' => self::iso($meeting->ends_at), 'reason' => 'From the sign-in sheet.'], $asTreasurer), 404, 'a class that is not timed')->assertJsonPath('error.code', 'notFound');
        $this->submit($event, $as)->assertStatus(200);
        $kept = $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->sole();
        $this->assertNull($kept->stopped_at, 'Submitting records no time for a class that is not timed.');
        $this->assertNull($kept->correction_reason);
        $this->travelBack();
    }

    public function test_submitting_attendance_records_the_stop_of_the_instructor_who_started_and_of_no_other(): void
    {
        [$event, $started] = $this->taughtClass();
        $other = $this->people->withSignIn();
        $this->teach($event, [$started, $other]);
        $meeting = $this->meetings($event)[0];
        $this->travelTo($meeting->starts_at->subMinutes(2));
        [, $as] = $this->signedIn(person: $started);
        $this->start($meeting, $started, $as)->assertStatus(200);
        $this->travelTo($meeting->ends_at->addMinutes(6));
        [, $as] = $this->signedIn(person: $started);

        $this->submit($event, $as)->assertStatus(200);

        $entry = $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->sole();
        $this->assertNotNull($entry->started_at);
        $this->assertNotNull($entry->stopped_at);
        $this->assertSame([$started->id, self::iso($meeting->starts_at->subMinutes(2)), self::iso($meeting->ends_at->addMinutes(6))], [$entry->person_id, self::iso($entry->started_at), self::iso($entry->stopped_at)]);
        $items = (array) $this->listed($event, $this->treasurer()[1])->assertStatus(200)->json('items');
        $others = array_values(array_filter($items, static fn (array $item): bool => $item['instructor']['id'] === $other->public_id));
        $this->assertSame([null, null], [$others[0]['startedAt'], $others[0]['stoppedAt']], 'One who did not start has nothing recorded.');
        $this->travelBack();
    }

    public function test_submitting_records_the_stop_at_each_meeting_whose_times_are_still_taken_and_not_at_one_twelve_hours_past(): void
    {
        [$event, $teacher] = $this->taughtClass(3, 2);
        [$first, $second] = $this->meetings($event);
        foreach ([$first, $second] as $meeting) {
            $this->travelTo($meeting->starts_at);
            $this->start($meeting, $teacher, $this->signedIn(person: $teacher)[1])->assertStatus(200);
        }
        $this->travelTo($second->starts_at->addHours(12));
        [, $as] = $this->signedIn(person: $teacher);

        $this->submit($event, $as)->assertStatus(200);

        $this->assertNull($this->stored(EventTimeEntry::class)->where('meeting_id', $first->id)->sole()->stopped_at, 'A meeting a week past keeps its scheduled end.');
        $stopped = $this->stored(EventTimeEntry::class)->where('meeting_id', $second->id)->sole()->stopped_at;
        $this->assertNotNull($stopped);
        $this->assertSame(self::iso($second->starts_at->addHours(12)), self::iso($stopped), 'Twelve hours after the start is still inside.');

        [$late, $lateTeacher] = $this->taughtClass(4);
        $lateMeeting = $this->meetings($late)[0];
        $this->travelTo($lateMeeting->starts_at);
        $this->start($lateMeeting, $lateTeacher, $this->signedIn(person: $lateTeacher)[1])->assertStatus(200);
        $this->travelTo($lateMeeting->starts_at->addHours(12)->addMinute());
        [, $asLate] = $this->signedIn(person: $lateTeacher);
        $this->submit($late, $asLate)->assertStatus(200);
        $this->assertNull($this->stored(EventTimeEntry::class)->where('meeting_id', $lateMeeting->id)->sole()->stopped_at, 'Past twelve hours the scheduled end stands.');
        $this->travelBack();
    }

    public function test_submitting_stamps_only_the_meeting_being_taught_and_an_earlier_one_of_the_day_keeps_its_scheduled_end(): void
    {
        [$event, $teacher] = $this->taughtClass(3, 2);
        [$morning, $afternoon] = $this->meetings($event);
        $nine = $morning->starts_at;
        $this->byHand($morning, ['starts_at' => $nine, 'ends_at' => $nine->addHours(3)]);
        $this->byHand($afternoon, ['starts_at' => $nine->addHours(4), 'ends_at' => $nine->addHours(7)]);
        foreach ([$nine, $nine->addHours(4)] as $at) {
            $this->travelTo($at);
            [$meeting] = array_values(array_filter($this->meetings($event), static fn (EventMeeting $one): bool => $one->starts_at->equalTo($at)));
            $this->start($meeting, $teacher, $this->signedIn(person: $teacher)[1])->assertStatus(200);
        }
        $this->travelTo($nine->addHours(7)->addMinutes(5));

        $this->submit($event, $this->signedIn(person: $teacher)[1])->assertStatus(200);

        $this->assertNull($this->stored(EventTimeEntry::class)->where('meeting_id', $morning->id)->sole()->stopped_at, 'The morning has no stop from the submitting.');
        $stopped = $this->stored(EventTimeEntry::class)->where('meeting_id', $afternoon->id)->sole()->stopped_at;
        $this->assertNotNull($stopped);
        $this->assertSame(self::iso($nine->addHours(7)->addMinutes(5)), self::iso($stopped));
        $submitted = $this->stored(Event::class)->whereKey($event->id)->sole();
        $this->assertSame([$teacher->id => 3 * 3600 + 3 * 3600 + 300], $this->app->make(ClassTimes::class)->getSecondsTaught($submitted, [$teacher->id]), 'The morning to its scheduled end, the afternoon to the submitting.');
        $this->travelBack();
    }

    public function test_end_class_with_no_start_records_the_stop_and_a_start_after_it_changes_nothing(): void
    {
        [$event, $teacher] = $this->taughtClass(3, 2);
        [$first] = $this->meetings($event);
        $this->travelTo($first->ends_at);
        [, $as] = $this->signedIn(person: $teacher);

        $this->end($first, $teacher, $as)->assertStatus(200)->assertJsonPath('startedAt', null)->assertJsonPath('stoppedAt', self::iso($first->ends_at));
        $this->travelTo($first->ends_at->addMinutes(2));
        $this->start($first, $teacher, $as)->assertStatus(200)->assertJsonPath('startedAt', null)->assertJsonPath('stoppedAt', self::iso($first->ends_at));

        $entry = $this->stored(EventTimeEntry::class)->where('meeting_id', $first->id)->sole();
        $this->assertNull($entry->started_at, 'A start after the end would come after it, so none is recorded.');
        $this->travelBack();
    }

    public function test_a_correction_of_a_time_on_a_canceled_class_is_refused(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $meeting = $this->meetings($event)[0];
        $this->assertInstanceOf(Event::class, $this->app->make(EventRepository::class)->cancel($event, 'The room is closed.'));
        [, $asTreasurer] = $this->treasurer();

        $this->correct($meeting, $teacher, ['startedAt' => self::iso($meeting->starts_at), 'stoppedAt' => self::iso($meeting->ends_at), 'reason' => 'From the sign-in sheet.'], $asTreasurer)
            ->assertStatus(409)->assertJsonPath('error.code', 'eventCanceled');
        $this->assertSame(0, $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->count());
    }

    public function test_a_submission_that_is_refused_records_no_stop(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $meeting = $this->meetings($event)[0];
        $this->travelTo($meeting->starts_at->subMinutes(30));
        [, $as] = $this->signedIn(person: $teacher);
        $this->start($meeting, $teacher, $as)->assertStatus(200);

        $this->submit($event, $as)->assertStatus(422)->assertJsonPath('error.code', 'lastMeetingNotStarted');

        $this->assertNull($this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->sole()->stopped_at);
        $this->travelBack();
    }

    public function test_while_the_migration_is_pending_attendance_is_submitted_as_before(): void
    {
        [$event] = $this->taughtClass();
        $window = $this->app->make(MigrationWindow::class);
        $locked = $this->stored(Event::class)->whereKey($event->id)->sole();

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('DROP TABLE event_time_entries');
            });
            $ending = new TimeEntryClassEnding(new TimeEntriesTable($this->app->make(ConnectionResolverInterface::class)), $this->app->make(TimeEntries::class));

            $ending->recordEnding($locked, new \DateTimeImmutable);
            $this->assertFalse(Schema::hasTable('event_time_entries'), 'Nothing asked of a table that is not there.');
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_correction_sets_both_times_with_a_reason_at_any_time_and_the_audit_trail_keeps_before_and_after(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $meeting = $this->meetings($event)[0];
        $this->travelTo($meeting->starts_at->addMinutes(3));
        [, $as] = $this->signedIn(person: $teacher);
        $this->start($meeting, $teacher, $as)->assertStatus(200);
        $this->submit($event, $as)->assertStatus(200);
        $this->start($meeting, $teacher, $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->travelBack();
        [$treasurer, $asTreasurer] = $this->treasurer();
        $entry = $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->sole();
        $reason = 'Started on time; the phone was slow to load.';

        $this->correct($meeting, $teacher, ['startedAt' => self::iso($meeting->ends_at), 'stoppedAt' => self::iso($meeting->starts_at), 'reason' => $reason], $asTreasurer)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['stoppedAt']]]);
        $this->correct($meeting, $teacher, ['startedAt' => self::iso($meeting->starts_at), 'reason' => $reason], $asTreasurer)->assertStatus(400);
        $this->correct($meeting, $teacher, ['startedAt' => self::iso($meeting->starts_at), 'stoppedAt' => null, 'reason' => $reason, 'note' => 'x'], $asTreasurer)->assertStatus(400);
        $response = $this->correct($meeting, $teacher, ['startedAt' => self::iso($meeting->starts_at), 'stoppedAt' => null, 'reason' => $reason], $asTreasurer)->assertStatus(200)
            ->assertJsonPath('startedAt', self::iso($meeting->starts_at))->assertJsonPath('stoppedAt', null)
            ->assertJsonPath('correction.reason', $reason)->assertJsonPath('correction.correctedBy.id', $treasurer->public_id);
        $this->assertNotNull($response->json('correction.correctedAt'));

        $audit = DB::table('audit_entries')->where('record_public_id', $entry->public_id)->where('action', 'updated')->orderByDesc('sequence')->first();
        $this->assertNotNull($audit);
        $changes = array_column(json_decode((string) $audit->changes, true, 8, JSON_THROW_ON_ERROR), null, 'field');
        $this->assertSame([self::iso($meeting->starts_at->addMinutes(3)), self::iso($meeting->starts_at)], [self::iso(new \DateTimeImmutable((string) $changes['startedAt']['before'])), self::iso(new \DateTimeImmutable((string) $changes['startedAt']['after']))]);
        $this->assertSame($reason, $changes['correctionReason']['after']);
        $this->assertSame($treasurer->public_id, $audit->actor_person_id);
    }

    public function test_a_correction_of_a_person_who_does_not_teach_the_class_and_has_no_entry_is_not_found_and_one_who_has_no_row_gets_one(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $meeting = $this->meetings($event)[0];
        [, $asTreasurer] = $this->treasurer();
        $body = ['startedAt' => null, 'stoppedAt' => self::iso($meeting->ends_at), 'reason' => 'Start class was not pressed.'];

        $this->answered($this->correct($meeting, $this->people->withSignIn(), $body, $asTreasurer), 404, 'a person who does not teach it')->assertJsonPath('error.code', 'notFound');
        $this->correct($meeting, $teacher, $body, $asTreasurer)->assertStatus(200)->assertJsonPath('startedAt', null)->assertJsonPath('stoppedAt', self::iso($meeting->ends_at));
        $this->assertSame(1, $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->where('person_id', $teacher->id)->count());
    }

    public function test_the_list_holds_every_instructor_at_every_meeting_and_one_taken_off_with_a_recorded_time(): void
    {
        $event = $this->aClass(3, 2);
        [$ann, $bob, $cy] = [$this->people->withSignIn(), $this->people->withSignIn(), $this->people->withSignIn()];
        $this->teach($event, [$ann, $bob]);
        $this->timed($event);
        [$first, $second] = $this->meetings($event);
        $this->travelTo($first->starts_at);
        $this->start($first, $bob, $this->signedIn(person: $bob)[1])->assertStatus(200);
        $this->travelBack();
        $this->teach($event, [$ann, $cy]);
        [, $asTreasurer] = $this->treasurer();

        $items = (array) $this->listed($event, $asTreasurer)->assertStatus(200)->json('items');
        $expected = [];
        foreach ([$first, $second] as $meeting) {
            $here = $meeting->id === $first->id ? [$ann, $bob, $cy] : [$ann, $cy];
            usort($here, static fn (Person $a, Person $b): int => [$a->display_name, $a->id] <=> [$b->display_name, $b->id]);
            foreach ($here as $person) {
                $expected[] = [$meeting->public_id, $person->public_id];
            }
        }
        $this->assertSame($expected, array_map(static fn (array $item): array => [$item['meetingId'], $item['instructor']['id']], $items));
        $bobs = array_values(array_filter($items, static fn (array $item): bool => $item['instructor']['id'] === $bob->public_id));
        $this->assertSame(self::iso($first->starts_at), $bobs[0]['startedAt'], 'The time of one taken off is kept on the list.');
        $anns = array_values(array_filter($items, static fn (array $item): bool => $item['instructor']['id'] === $ann->public_id));
        $this->assertSame([null, null, null], [$anns[0]['startedAt'], $anns[0]['stoppedAt'], $anns[0]['correction']], 'An instructor with no row is listed with nothing recorded.');

        $this->listed($event, $asTreasurer, '?meetingId='.$second->public_id)->assertStatus(200)->assertJsonCount(2, 'items');
        $paged = $this->listed($event, $asTreasurer, '?limit=2')->assertStatus(200)->assertJsonCount(2, 'items');
        $this->listed($event, $asTreasurer, '?limit=2&cursor='.$paged->json('nextCursor'))->assertStatus(200)->assertJsonCount(2, 'items')->assertJsonPath('items.0.meetingId', $expected[2][0]);
        $this->listed($event, $asTreasurer, '?meetingId='.$this->meetings($this->aClass(4))[0]->public_id)->assertStatus(200)->assertJsonCount(0, 'items');
    }

    public function test_the_list_is_read_in_a_fixed_number_of_statements(): void
    {
        $small = $this->aClass(3);
        $this->teach($small, [$this->people->withSignIn()]);
        $large = $this->aClass(5, 4);
        $people = [$this->people->withSignIn(), $this->people->withSignIn(), $this->people->withSignIn()];
        $this->teach($large, $people);
        $this->timed($large);
        $this->travelTo($this->meetings($large)[0]->starts_at);
        foreach ($people as $person) {
            $this->start($this->meetings($large)[0], $person, $this->signedIn(person: $person)[1])->assertStatus(200);
        }
        $this->travelBack();

        $this->assertSame($this->statementsOf($small), $this->statementsOf($large));
    }

    public function test_a_merge_carries_an_entry_and_who_corrected_it_and_the_record_passes_the_census(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $meeting = $this->meetings($event)[0];
        [$treasurer, $asTreasurer] = $this->treasurer();
        $this->correct($meeting, $teacher, ['startedAt' => self::iso($meeting->starts_at), 'stoppedAt' => self::iso($meeting->ends_at), 'reason' => 'Entered from the sign-in sheet.'], $asTreasurer)->assertStatus(200);
        $keptTeacher = $this->people->person();
        $keptTreasurer = $this->people->person();
        $holder = $this->app->make(TimeEntryReferenceHolder::class);

        $this->assertNull($holder->checkMerge(new PersonMerge($teacher, $keptTeacher, null)));
        DB::transaction(static function () use ($holder, $teacher, $keptTeacher, $treasurer, $keptTreasurer): void {
            $holder->moveReferences(new PersonMerge($teacher, $keptTeacher, null));
            $holder->moveReferences(new PersonMerge($treasurer, $keptTreasurer, null));
        });

        $stored = $this->stored(EventTimeEntry::class)->where('meeting_id', $meeting->id)->sole();
        $this->assertSame([$keptTeacher->id, $keptTreasurer->id], [$stored->person_id, $stored->corrected_by_person_id]);
        $this->assertSame([], AuditedModelCensus::findings([EventTimeEntry::class]));
        $this->assertContains('event_time_entries', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['event_time_entries']));
    }

    /**
     * How many statements the list of a class's entries takes.
     *
     * @param  Event  $event  The class.
     */
    private function statementsOf(Event $event): int
    {
        $resources = $this->app->make(TimeEntryResources::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $resources->page($event, null, new PageRequest);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /**
     * Write a meeting's times by hand, through its audited model, for a day of two meetings that nothing
     * else here makes.
     *
     * @param  EventMeeting  $meeting  The meeting.
     * @param  array<string, mixed>  $values  The columns to write.
     */
    private function byHand(EventMeeting $meeting, array $values): void
    {
        DB::transaction(function () use ($meeting, $values): void {
            $stored = $this->stored(EventMeeting::class)->whereKey($meeting->id)->lockForUpdate()->firstOrFail();
            $stored->forceFill($values);
            $stored->save();
        });
    }
}

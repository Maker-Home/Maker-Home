<?php

declare(strict_types=1);

namespace Tests\Feature\TimeEntries;

use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Models\TimeEntries\TimeEntry;
use App\Services\Audit\MigrationWindow;
use App\Services\InstructorPay\PayArrangements;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRepository;
use App\Services\TimeEntries\TimeEntries;
use App\Services\TimeEntries\TimeEntriesTable;
use App\Services\TimeEntries\TimeEntryReferenceHolder;
use App\Services\TimeEntries\TimeEntryResources;
use App\Services\TimeEntries\TimeEntrySessionEnding;
use App\Support\Api\PageRequest;
use App\Support\People\PersonMerge;
use App\Support\Sessions\SessionSettings;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * What Start session, End session, the submission of attendance, the correction and the list do (docs/design.md INS-1,
 * INS-2, POR-12, EVT-11, MEM-14): only a class paid by the hours taught is timed, and one that is not is
 * not started, lists nothing, has no time to correct and records none at its submission; Start session is
 * taken without a word from the organization's minutes before the session starts, warned of earlier and
 * taken once confirmed, or refused earlier where the organization says so, and End session from the start
 * of the session's day, each until attendance is submitted and for twelve hours after the scheduled start,
 * at the server's moment, once; submitting the attendance records its moment as the stop of each
 * instructor who started, while its times are still taken, and a submission refused records nothing; a
 * correction sets both times with a reason at any time, and the audit trail keeps the times before and
 * after; the list holds every instructor, a stored row or not, and the entry of a person since taken off,
 * in a fixed number of statements; a merge carries an entry; and the record passes the audit census.
 */
final class TimeEntryOperationsTest extends TimeEntriesTestCase
{
    public function test_a_start_is_taken_from_an_hour_before_once_warned_of_earlier_and_refused_twelve_hours_after_the_start(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $days = $this->app->make(SessionDays::class);
        $from = $session->starts_at->subMinutes(SessionSettings::DEFAULT_EARLY_CHECK_IN_MINUTES);
        $starts = $days->local($session->starts_at);

        $this->travelTo($from->subSecond());
        [, $as] = $this->signedIn(person: $teacher);
        $this->start($session, $teacher, $as)->assertStatus(409)->assertJsonPath('error.code', 'tooEarly')
            ->assertJsonPath('error.message', 'This class starts '.$starts->format('l, F j').' at '.$starts->format('g:i a').'. Start it anyway?');
        $this->start($session, $teacher, $as, false)->assertStatus(409)->assertJsonPath('error.code', 'tooEarly');
        $this->assertSame(0, $this->stored(TimeEntry::class)->where('session_id', $session->id)->count(), 'No row is made before a press is taken.');
        $this->start($session, $teacher, $as, true)->assertStatus(200)->assertJsonPath('startedAt', self::iso($from->subSecond()));

        [$other, $otherTeacher] = $this->taughtClass();
        $this->travelTo($other->starts_at->subMinutes(SessionSettings::DEFAULT_EARLY_CHECK_IN_MINUTES));
        [, $asOther] = $this->signedIn(person: $otherTeacher);
        $this->start($other, $otherTeacher, $asOther)->assertStatus(200)->assertJsonPath('startedAt', self::iso($other->starts_at->subMinutes(SessionSettings::DEFAULT_EARLY_CHECK_IN_MINUTES)))
            ->assertJsonPath('scheduledStartsAt', self::iso($other->starts_at))->assertJsonPath('scheduledEndsAt', self::iso($other->ends_at));
        $this->travelTo($other->starts_at);
        [, $asOther] = $this->signedIn(person: $otherTeacher);
        $this->start($other, $otherTeacher, $asOther)->assertStatus(200)->assertJsonPath('startedAt', self::iso($other->starts_at->subMinutes(SessionSettings::DEFAULT_EARLY_CHECK_IN_MINUTES)));
        $this->assertSame(1, $this->stored(TimeEntry::class)->where('session_id', $other->id)->count(), 'A repeat changes nothing.');

        $this->travelTo($session->starts_at->addHours(12)->addMinute());
        [, $as] = $this->signedIn(person: $teacher);
        $this->start($session, $teacher, $as, true)->assertStatus(422)->assertJsonPath('error.code', 'notTeachingTime')
            ->assertJsonPath('error.message', 'You can\'t start a class more than 12 hours after its start time. An admin who manages money can correct the times.');
        $this->travelBack();
    }

    public function test_where_an_early_start_is_refused_outright_it_is_refused_whatever_it_carries_and_the_minutes_are_the_settings(): void
    {
        $this->settings->set(SessionSettings::EARLY_CHECK_IN_REFUSED, true);
        $this->settings->set(SessionSettings::EARLY_CHECK_IN_MINUTES, 15);
        [$session, $teacher] = $this->taughtClass();
        $days = $this->app->make(SessionDays::class);
        $from = $days->local($session->starts_at->subMinutes(15));

        $this->travelTo($session->starts_at->subMinutes(15)->subSecond());
        [, $as] = $this->signedIn(person: $teacher);
        $this->start($session, $teacher, $as, true)->assertStatus(422)->assertJsonPath('error.code', 'notTeachingTime')
            ->assertJsonPath('error.message', 'You can\'t start this class until '.$from->format('g:i a').' on '.$from->format('l, F j').'.');
        $this->start($session, $teacher, $as)->assertStatus(422)->assertJsonPath('error.code', 'notTeachingTime');
        $this->assertSame(0, $this->stored(TimeEntry::class)->where('session_id', $session->id)->count());

        $this->travelTo($session->starts_at->subMinutes(15));
        [, $as] = $this->signedIn(person: $teacher);
        $this->start($session, $teacher, $as)->assertStatus(200);
        $this->travelBack();
    }

    public function test_end_class_records_the_stop_once_and_is_refused_twelve_hours_after_the_start(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $this->travelTo($session->starts_at);
        $this->start($session, $teacher, $this->signedIn(person: $teacher)[1])->assertStatus(200);
        $this->travelTo($session->ends_at);
        [, $as] = $this->signedIn(person: $teacher);

        $this->end($session, $teacher, $as)->assertStatus(200)->assertJsonPath('startedAt', self::iso($session->starts_at))->assertJsonPath('stoppedAt', self::iso($session->ends_at));
        $this->travelTo($session->ends_at->addMinutes(5));
        $this->end($session, $teacher, $as)->assertStatus(200)->assertJsonPath('stoppedAt', self::iso($session->ends_at));

        [$late, $lateTeacher] = $this->taughtClass(4);
        $this->travelTo($late->starts_at->addHours(12)->addMinute());
        $this->end($late, $lateTeacher, $this->signedIn(person: $lateTeacher)[1])->assertStatus(422)->assertJsonPath('error.code', 'notTeachingTime')
            ->assertJsonPath('error.message', 'You can\'t end a class more than 12 hours after its start time. An admin who manages money can correct the times.');
        $this->assertSame(0, $this->stored(TimeEntry::class)->where('session_id', $late->id)->count());
        $this->travelBack();
    }

    public function test_submitting_after_end_class_leaves_the_stop_as_pressed(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $this->start($session, $teacher, $as)->assertStatus(200);
        $this->travelTo($session->starts_at->addHour());
        $this->end($session, $teacher, $as)->assertStatus(200);
        $this->travelTo($session->starts_at->addHours(2));

        $this->submit($session, $this->signedIn(person: $teacher)[1])->assertStatus(200);

        $stopped = $this->stored(TimeEntry::class)->where('session_id', $session->id)->sole()->stopped_at;
        $this->assertNotNull($stopped);
        $this->assertSame(self::iso($session->starts_at->addHour()), self::iso($stopped));
        $this->travelBack();
    }

    public function test_a_class_that_is_not_timed_is_not_started_lists_nothing_and_its_times_are_not_found(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $this->travelTo($session->starts_at->addMinutes(30));
        [, $as] = $this->signedIn(person: $teacher);
        [, $asTreasurer] = $this->treasurer();
        // A time recorded while the class was timed stays stored, and is shown nowhere.
        $this->start($session, $teacher, $as)->assertStatus(200);
        $this->assertTrue($this->app->make(PayArrangements::class)->clearForSession($session));

        $this->start($session, $teacher, $as)->assertStatus(422)->assertJsonPath('error.code', 'notTeachingTime')
            ->assertJsonPath('error.message', 'This class isn\'t timed, so there is nothing to start.');
        $this->end($session, $teacher, $as)->assertStatus(422)->assertJsonPath('error.code', 'notTeachingTime')
            ->assertJsonPath('error.message', 'This class isn\'t timed, so there is nothing to end.');
        $this->listed($session, $as)->assertStatus(200)->assertJsonCount(0, 'items');
        $this->listed($session, $asTreasurer)->assertStatus(200)->assertJsonCount(0, 'items');
        $this->answered($this->correct($session, $teacher, ['startedAt' => self::iso($session->starts_at), 'stoppedAt' => self::iso($session->ends_at), 'reason' => 'From the sign-in sheet.'], $asTreasurer), 404, 'a class that is not timed')->assertJsonPath('error.code', 'notFound');
        $this->submit($session, $as)->assertStatus(200);
        $kept = $this->stored(TimeEntry::class)->where('session_id', $session->id)->sole();
        $this->assertNull($kept->stopped_at, 'Submitting records no time for a class that is not timed.');
        $this->assertNull($kept->correction_reason);
        $this->travelBack();
    }

    public function test_submitting_attendance_records_the_stop_of_the_instructor_who_started_and_of_no_other(): void
    {
        [$session, $started] = $this->taughtClass();
        $other = $this->people->withSignIn();
        $this->teach($session, [$started, $other]);
        $this->travelTo($session->starts_at->subMinutes(2));
        [, $as] = $this->signedIn(person: $started);
        $this->start($session, $started, $as)->assertStatus(200);
        $this->travelTo($session->ends_at->addMinutes(6));
        [, $as] = $this->signedIn(person: $started);

        $this->submit($session, $as)->assertStatus(200);

        $entry = $this->stored(TimeEntry::class)->where('session_id', $session->id)->sole();
        $this->assertNotNull($entry->started_at);
        $this->assertNotNull($entry->stopped_at);
        $this->assertSame([$started->id, self::iso($session->starts_at->subMinutes(2)), self::iso($session->ends_at->addMinutes(6))], [$entry->person_id, self::iso($entry->started_at), self::iso($entry->stopped_at)]);
        $items = (array) $this->listed($session, $this->treasurer()[1])->assertStatus(200)->json('items');
        $others = array_values(array_filter($items, static fn (array $item): bool => $item['instructor']['id'] === $other->public_id));
        $this->assertSame([null, null], [$others[0]['startedAt'], $others[0]['stoppedAt']], 'One who did not start has nothing recorded.');
        $this->travelBack();
    }

    public function test_submitting_records_the_stop_up_to_twelve_hours_after_the_start_and_not_later(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $this->travelTo($session->starts_at);
        $this->start($session, $teacher, $this->signedIn(person: $teacher)[1])->assertStatus(200);
        $this->travelTo($session->starts_at->addHours(12));
        [, $as] = $this->signedIn(person: $teacher);

        $this->submit($session, $as)->assertStatus(200);

        $stopped = $this->stored(TimeEntry::class)->where('session_id', $session->id)->sole()->stopped_at;
        $this->assertNotNull($stopped);
        $this->assertSame(self::iso($session->starts_at->addHours(12)), self::iso($stopped), 'Twelve hours after the start is still inside.');

        [$late, $lateTeacher] = $this->taughtClass(4);
        $this->travelTo($late->starts_at);
        $this->start($late, $lateTeacher, $this->signedIn(person: $lateTeacher)[1])->assertStatus(200);
        $this->travelTo($late->starts_at->addHours(12)->addMinute());
        [, $asLate] = $this->signedIn(person: $lateTeacher);
        $this->submit($late, $asLate)->assertStatus(200);
        $this->assertNull($this->stored(TimeEntry::class)->where('session_id', $late->id)->sole()->stopped_at, 'Past twelve hours the scheduled end stands.');
        $this->travelBack();
    }

    public function test_end_class_with_no_start_records_the_stop_and_a_start_after_it_changes_nothing(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $this->travelTo($session->ends_at);
        [, $as] = $this->signedIn(person: $teacher);

        $this->end($session, $teacher, $as)->assertStatus(200)->assertJsonPath('startedAt', null)->assertJsonPath('stoppedAt', self::iso($session->ends_at));
        $this->travelTo($session->ends_at->addMinutes(2));
        $this->start($session, $teacher, $as)->assertStatus(200)->assertJsonPath('startedAt', null)->assertJsonPath('stoppedAt', self::iso($session->ends_at));

        $entry = $this->stored(TimeEntry::class)->where('session_id', $session->id)->sole();
        $this->assertNull($entry->started_at, 'A start after the end would come after it, so none is recorded.');
        $this->travelBack();
    }

    public function test_a_correction_of_a_time_on_a_canceled_class_is_refused(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($session, 'The room is closed.'));
        [, $asTreasurer] = $this->treasurer();

        $this->correct($session, $teacher, ['startedAt' => self::iso($session->starts_at), 'stoppedAt' => self::iso($session->ends_at), 'reason' => 'From the sign-in sheet.'], $asTreasurer)
            ->assertStatus(409)->assertJsonPath('error.code', 'sessionCanceled');
        $this->assertSame(0, $this->stored(TimeEntry::class)->where('session_id', $session->id)->count());
    }

    public function test_a_submission_that_is_refused_records_no_stop(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $this->travelTo($session->starts_at->subMinutes(30));
        [, $as] = $this->signedIn(person: $teacher);
        $this->start($session, $teacher, $as)->assertStatus(200);

        $this->submit($session, $as)->assertStatus(422)->assertJsonPath('error.code', 'sessionNotStarted');

        $this->assertNull($this->stored(TimeEntry::class)->where('session_id', $session->id)->sole()->stopped_at);
        $this->travelBack();
    }

    public function test_while_the_migration_is_pending_attendance_is_submitted_as_before(): void
    {
        [$session] = $this->taughtClass();
        $window = $this->app->make(MigrationWindow::class);
        $locked = $this->stored(Session::class)->whereKey($session->id)->sole();

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('DROP TABLE time_entries');
            });
            $ending = new TimeEntrySessionEnding(new TimeEntriesTable($this->app->make(ConnectionResolverInterface::class)), $this->app->make(TimeEntries::class));

            $ending->recordEnding($locked, new \DateTimeImmutable);
            $this->assertFalse(Schema::hasTable('time_entries'), 'Nothing asked of a table that is not there.');
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_correction_sets_both_times_with_a_reason_at_any_time_and_the_audit_trail_keeps_before_and_after(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $this->travelTo($session->starts_at->addMinutes(3));
        [, $as] = $this->signedIn(person: $teacher);
        $this->start($session, $teacher, $as)->assertStatus(200);
        $this->submit($session, $as)->assertStatus(200);
        $this->start($session, $teacher, $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->travelBack();
        [$treasurer, $asTreasurer] = $this->treasurer();
        $entry = $this->stored(TimeEntry::class)->where('session_id', $session->id)->sole();
        $reason = 'Started on time; the phone was slow to load.';

        $this->correct($session, $teacher, ['startedAt' => self::iso($session->ends_at), 'stoppedAt' => self::iso($session->starts_at), 'reason' => $reason], $asTreasurer)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['stoppedAt']]]);
        $this->correct($session, $teacher, ['startedAt' => self::iso($session->starts_at), 'reason' => $reason], $asTreasurer)->assertStatus(400);
        $this->correct($session, $teacher, ['startedAt' => self::iso($session->starts_at), 'stoppedAt' => null, 'reason' => $reason, 'note' => 'x'], $asTreasurer)->assertStatus(400);
        $response = $this->correct($session, $teacher, ['startedAt' => self::iso($session->starts_at), 'stoppedAt' => null, 'reason' => $reason], $asTreasurer)->assertStatus(200)
            ->assertJsonPath('startedAt', self::iso($session->starts_at))->assertJsonPath('stoppedAt', null)
            ->assertJsonPath('correction.reason', $reason)->assertJsonPath('correction.correctedBy.id', $treasurer->public_id);
        $this->assertNotNull($response->json('correction.correctedAt'));

        $audit = DB::table('audit_entries')->where('record_public_id', $entry->public_id)->where('action', 'updated')->orderByDesc('sequence')->first();
        $this->assertNotNull($audit);
        $changes = array_column(json_decode((string) $audit->changes, true, 8, JSON_THROW_ON_ERROR), null, 'field');
        $this->assertSame([self::iso($session->starts_at->addMinutes(3)), self::iso($session->starts_at)], [self::iso(new \DateTimeImmutable((string) $changes['startedAt']['before'])), self::iso(new \DateTimeImmutable((string) $changes['startedAt']['after']))]);
        $this->assertSame($reason, $changes['correctionReason']['after']);
        $this->assertSame($treasurer->public_id, $audit->actor_person_id);
    }

    public function test_a_correction_of_a_person_who_does_not_teach_the_class_and_has_no_entry_is_not_found_and_one_who_has_no_row_gets_one(): void
    {
        [$session, $teacher] = $this->taughtClass();
        [, $asTreasurer] = $this->treasurer();
        $body = ['startedAt' => null, 'stoppedAt' => self::iso($session->ends_at), 'reason' => 'Start session was not pressed.'];

        $this->answered($this->correct($session, $this->people->withSignIn(), $body, $asTreasurer), 404, 'a person who does not teach it')->assertJsonPath('error.code', 'notFound');
        $this->correct($session, $teacher, $body, $asTreasurer)->assertStatus(200)->assertJsonPath('startedAt', null)->assertJsonPath('stoppedAt', self::iso($session->ends_at));
        $this->assertSame(1, $this->stored(TimeEntry::class)->where('session_id', $session->id)->where('person_id', $teacher->id)->count());
    }

    public function test_the_list_holds_every_instructor_and_one_taken_off_with_a_recorded_time(): void
    {
        $session = $this->aClass(days: 3);
        [$ann, $bob, $cy] = [$this->people->withSignIn(), $this->people->withSignIn(), $this->people->withSignIn()];
        $this->teach($session, [$ann, $bob]);
        $this->timed($session);
        $this->travelTo($session->starts_at);
        $this->start($session, $bob, $this->signedIn(person: $bob)[1])->assertStatus(200);
        $this->travelBack();
        $this->teach($session, [$ann, $cy]);
        [, $asTreasurer] = $this->treasurer();

        $items = (array) $this->listed($session, $asTreasurer)->assertStatus(200)->json('items');
        $here = [$ann, $bob, $cy];
        usort($here, static fn (Person $a, Person $b): int => [$a->display_name, $a->id] <=> [$b->display_name, $b->id]);
        $expected = array_map(static fn (Person $person): string => $person->public_id, $here);
        $this->assertSame($expected, array_map(static fn (array $item): string => $item['instructor']['id'], $items));
        $this->assertSame([$session->public_id], array_values(array_unique(array_map(static fn (array $item): string => $item['sessionId'], $items))));
        $bobs = array_values(array_filter($items, static fn (array $item): bool => $item['instructor']['id'] === $bob->public_id));
        $this->assertSame(self::iso($session->starts_at), $bobs[0]['startedAt'], 'The time of one taken off is kept on the list.');
        $anns = array_values(array_filter($items, static fn (array $item): bool => $item['instructor']['id'] === $ann->public_id));
        $this->assertSame([null, null, null], [$anns[0]['startedAt'], $anns[0]['stoppedAt'], $anns[0]['correction']], 'An instructor with no row is listed with nothing recorded.');

        $paged = $this->listed($session, $asTreasurer, '?limit=2')->assertStatus(200)->assertJsonCount(2, 'items');
        $this->listed($session, $asTreasurer, '?limit=2&cursor='.$paged->json('nextCursor'))->assertStatus(200)->assertJsonCount(1, 'items')->assertJsonPath('items.0.instructor.id', $expected[2]);
    }

    public function test_the_list_is_read_in_a_fixed_number_of_statements(): void
    {
        $small = $this->aClass(days: 3);
        $this->teach($small, [$this->people->withSignIn()]);
        $large = $this->aClass(days: 5);
        $people = [$this->people->withSignIn(), $this->people->withSignIn(), $this->people->withSignIn()];
        $this->teach($large, $people);
        $this->timed($large);
        $this->travelTo($large->starts_at);
        foreach ($people as $person) {
            $this->start($large, $person, $this->signedIn(person: $person)[1])->assertStatus(200);
        }
        $this->travelBack();

        $this->assertSame($this->statementsOf($small), $this->statementsOf($large));
    }

    public function test_a_merge_carries_an_entry_and_who_corrected_it_and_the_record_passes_the_census(): void
    {
        [$session, $teacher] = $this->taughtClass();
        [$treasurer, $asTreasurer] = $this->treasurer();
        $this->correct($session, $teacher, ['startedAt' => self::iso($session->starts_at), 'stoppedAt' => self::iso($session->ends_at), 'reason' => 'Entered from the sign-in sheet.'], $asTreasurer)->assertStatus(200);
        $keptTeacher = $this->people->person();
        $keptTreasurer = $this->people->person();
        $holder = $this->app->make(TimeEntryReferenceHolder::class);

        $this->assertNull($holder->checkMerge(new PersonMerge($teacher, $keptTeacher, null)));
        DB::transaction(static function () use ($holder, $teacher, $keptTeacher, $treasurer, $keptTreasurer): void {
            $holder->moveReferences(new PersonMerge($teacher, $keptTeacher, null));
            $holder->moveReferences(new PersonMerge($treasurer, $keptTreasurer, null));
        });

        $stored = $this->stored(TimeEntry::class)->where('session_id', $session->id)->sole();
        $this->assertSame([$keptTeacher->id, $keptTreasurer->id], [$stored->person_id, $stored->corrected_by_person_id]);
        $this->assertSame([], AuditedModelCensus::findings([TimeEntry::class]));
        $this->assertContains('time_entries', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['time_entries']));
    }

    /**
     * How many statements the list of a class's entries takes.
     *
     * @param  Session  $session  The class.
     */
    private function statementsOf(Session $session): int
    {
        $resources = $this->app->make(TimeEntryResources::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $resources->page($session, new PageRequest);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}

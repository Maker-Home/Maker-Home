<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Contracts\Sessions\SessionAttendance;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\SessionRegistration;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionInstructor;
use Illuminate\Support\Facades\DB;

/**
 * A change of the facts or of the instructors of this session, this and following sessions, or all sessions of a
 * run (docs/design.md EVT-15, EVT-1, EVT-11): each session of the range is changed by the rules of one session,
 * a published one announcing its own change, those that have started, are canceled or hold attendance are
 * left as they are, one refusal anywhere changes none of them, where a run is posted and when registration
 * closes are not set from another session, a range with no fact and a canceled session named are refused, an
 * session of no run is refused the two ranges past itself, and a session that keeps a repeat of its own with no
 * other session yet takes them. What the registrations open follows the range as the other facts do, alone or
 * beside them, announces nothing of its own, and is changed on no session where any part of the change is
 * refused.
 */
final class SessionRangeChangesTest extends SessionsTestCase
{
    public function test_an_edit_of_this_and_following_events_changes_the_event_and_those_after_it_each_announced(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(4);
        $this->hooks->announced = [];

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$run[1]->public_id, ['note' => 'Range night, upstairs', 'range' => 'thisAndFollowing'], $as)
            ->assertStatus(200)->assertJsonPath('id', $run[1]->public_id)->assertJsonPath('note', 'Range night, upstairs');

        $this->assertSame([null, 'Range night, upstairs', 'Range night, upstairs', 'Range night, upstairs'], array_map(fn (Session $session): ?string => $this->noteOf($session), $run));
        $this->assertSame(array_map(static fn (Session $session): array => [$session->public_id, ['note']], array_slice($run, 1)), $this->changes());

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$run[0]->public_id, ['note' => 'Range night, first', 'range' => 'thisSession'], $as)->assertStatus(200);
        $this->assertSame(['Range night, first', 'Range night, upstairs'], [$this->noteOf($run[0]), $this->noteOf($run[1])]);
    }

    public function test_an_edit_of_all_events_leaves_an_event_started_and_one_canceled(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(4);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$run[2]->public_id.'/cancel', ['reason' => 'The room is closed.'], $as)->assertStatus(200);
        $this->travelTo($this->stored(Session::class)->whereKey($run[0]->id)->sole()->starts_at->addHour());
        [, $as] = $this->admin();
        $this->hooks->announced = [];

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$run[3]->public_id, ['note' => 'Bring a jacket.', 'range' => 'allSessions'], $as)->assertStatus(200);

        $this->assertSame([null, 'Bring a jacket.', null, 'Bring a jacket.'], array_map(fn (Session $session): ?string => $this->fresh($session)->note, $run));
        $this->assertSame([[$run[1]->public_id, ['note']], [$run[3]->public_id, ['note']]], $this->changes());
    }

    public function test_one_refusal_in_a_range_of_edits_changes_no_event_and_a_listing_choice_with_a_range_is_refused(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(3, publish: false);
        $this->assertInstanceOf(Session::class, $this->sessions->publish($run[2]));
        $program = $this->ground->membersProgram($this->money(2500), 4);
        $this->hooks->announced = [];

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$run[0]->public_id, ['programId' => $program->id, 'range' => 'allSessions'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'programFixed');
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$run[0]->public_id, ['note' => 'Range night, renamed', 'listingChoices' => [], 'range' => 'thisAndFollowing'], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields', ['listingChoices' => 'Where a run is posted is set on its first event.']);

        $this->assertSame(array_map(static fn (Session $session): int => $session->program_id, $run), array_map(fn (Session $session): int => $this->fresh($session)->program_id, $run));
        $this->assertSame([null, null, null], array_map(fn (Session $session): ?string => $this->noteOf($session), $run));
        $this->assertSame([], $this->changes());
    }

    public function test_the_access_follows_each_range_alone_or_beside_the_facts_and_announces_only_the_facts(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(4);
        $this->hooks->announced = [];

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$run[1]->public_id, ['access' => self::window(300), 'range' => 'thisAndFollowing'], $as)
            ->assertStatus(200)->assertJsonPath('access.startsBeforeSeconds', 300);
        $this->assertSame([900, 300, 300, 300], $this->windowsOf($run));
        $this->assertSame([], $this->changes(), 'The access announces nothing.');

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$run[0]->public_id, ['note' => 'Bring a jacket.', 'access' => self::window(1200), 'range' => 'thisSession'], $as)->assertStatus(200);
        $this->assertSame([1200, 300, 300, 300], $this->windowsOf($run));
        $this->assertSame([[$run[0]->public_id, ['note']]], $this->changes(), 'The facts are announced once, without the access.');

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$run[1]->public_id, ['note' => 'Bring a lamp.', 'range' => 'allSessions'], $as)->assertStatus(200);
        $this->assertSame([1200, 300, 300, 300], $this->windowsOf($run), 'A change naming no access leaves each event\'s own.');

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$run[2]->public_id.'/cancel', ['reason' => 'The room is closed.'], $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$run[3]->public_id, ['access' => self::window(60), 'range' => 'allSessions'], $as)->assertStatus(200);
        $this->assertSame([60, 60, 300, 60], $this->windowsOf($run), 'A canceled event is left as it is.');
    }

    public function test_one_refusal_in_a_range_changes_the_access_of_no_event(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(3, publish: false);
        $this->assertInstanceOf(Session::class, $this->sessions->publish($run[2]));
        $program = $this->ground->membersProgram($this->money(2500), 4);
        $before = $this->auditEntries();

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$run[0]->public_id, ['programId' => $program->id, 'access' => self::window(300), 'range' => 'allSessions'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'programFixed');
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$run[0]->public_id, ['note' => 'Bring a jacket.', 'access' => [...self::window(300), 'areaIds' => [$this->unknownId()->value]], 'range' => 'allSessions'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');

        $this->assertSame([900, 900, 900], $this->windowsOf($run));
        $this->assertSame([null, null, null], array_map(fn (Session $session): ?string => $this->fresh($session)->note, $run));
        $this->assertSame($before, $this->auditEntries());
    }

    public function test_instructors_of_this_and_following_events_and_of_all_events_replace_each_one_s_list(): void
    {
        [, $as] = $this->namingAdmin();
        $run = $this->classRunOf(4);
        [$first, $second] = [$this->people->person(), $this->people->person()];
        $this->onProgramList($run[0], [$first, $second]);
        $path = '/api/v1/sessions/'.$run[2]->public_id.'/instructors';

        $this->callOperationFromRead('PUT', $path, ['personIds' => [$first->public_id], 'range' => 'thisAndFollowing'], $as)->assertStatus(200);
        $taught = $this->teachersOf($run);
        $this->assertSame([[$first->id], [$first->id]], array_slice($taught, 2));
        $this->assertNotContains($first->id, $taught[0]);
        $this->assertNotContains($first->id, $taught[1]);

        $this->callOperationFromRead('PUT', $path, ['personIds' => [$second->public_id], 'range' => 'allSessions'], $as)->assertStatus(200);
        $this->assertSame([[$second->id], [$second->id], [$second->id], [$second->id]], $this->teachersOf($run));
    }

    public function test_a_person_not_on_the_program_s_list_refused_for_one_event_of_the_range_sets_nobody_on_any(): void
    {
        [, $as] = $this->namingAdmin();
        $run = $this->classRunOf(3);
        [$listed, $unlisted] = [$this->people->person(), $this->people->person()];
        $this->onProgramList($run[0], [$listed]);
        // Named on the first session already, before the program's list was asked, so it stays there unasked.
        DB::transaction(static fn (): bool => (new SessionInstructor(['session_id' => $run[0]->id, 'person_id' => $unlisted->id]))->save());
        $before = $this->teachersOf($run);

        $this->callOperationFromRead('PUT', '/api/v1/sessions/'.$run[0]->public_id.'/instructors', ['personIds' => [$listed->public_id, $unlisted->public_id], 'range' => 'allSessions'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'notProgramInstructor');

        $this->assertSame($before, $this->teachersOf($run), 'Nobody is set on any event, the first included.');
    }

    public function test_an_event_of_no_run_is_refused_the_two_ranges_of_an_edit_and_of_its_instructors(): void
    {
        [, $as] = $this->namingAdmin();
        $session = $this->sessions->event('Range evening', [$this->ground->category()], self::elsewhere(), $this->at(3), ['registration' => SessionRegistration::None]);
        $host = $this->people->person();

        foreach (['thisAndFollowing', 'allSessions'] as $range) {
            $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, ['note' => 'Range evening, renamed', 'range' => $range], $as)
                ->assertStatus(400)->assertJsonPath('error.fields', ['range' => 'This event is not part of a run.']);
            $this->callOperationFromRead('PUT', '/api/v1/sessions/'.$session->public_id.'/instructors', ['personIds' => [$host->public_id], 'range' => $range], $as)
                ->assertStatus(400)->assertJsonPath('error.fields', ['range' => 'This event is not part of a run.']);
        }

        $this->assertNull($this->noteOf($session));
        $this->assertSame([[]], $this->teachersOf([$session]));
    }

    public function test_the_hours_registration_closes_go_to_each_event_of_a_range_and_a_range_with_no_fact_is_refused(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(3);
        $path = '/api/v1/sessions/'.$run[1]->public_id;

        $this->callOperationFromRead('PATCH', $path, ['range' => 'allSessions'], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperationFromRead('PATCH', $path, ['registrationClosesHoursBefore' => 6, 'range' => 'thisAndFollowing'], $as)->assertStatus(200);

        $this->assertSame([null, 6, 6], array_map(fn (Session $session): mixed => $this->fresh($session)->registration_closes_hours_before, $run));
    }

    public function test_a_canceled_event_named_with_a_range_is_refused_and_changes_no_event(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(3);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$run[1]->public_id.'/cancel', ['reason' => 'The room is closed.'], $as)->assertStatus(200);

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$run[1]->public_id, ['note' => 'Range night, renamed', 'range' => 'allSessions'], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'sessionCanceled');

        $this->assertSame([null, null, null], array_map(fn (Session $session): ?string => $this->noteOf($session), $run));
    }

    public function test_an_event_that_holds_attendance_is_left_as_it_is_by_an_edit_and_by_instructors_of_all_events(): void
    {
        [, $as] = $this->namingAdmin();
        $run = $this->classRunOf(3);
        $teacher = $this->people->person();
        $this->onProgramList($run[0], [$teacher]);
        $held = [$run[1]->id];
        $this->swap(SessionAttendance::class, new class($held) implements SessionAttendance
        {
            /**
             * Which sessions hold attendance, whatever is recorded at them.
             *
             * @param  list<int>  $held  The row keys of the sessions that hold attendance.
             */
            public function __construct(private readonly array $held) {}

            /**
             * Of some sessions, those given as holding attendance.
             *
             * @param  list<int>  $sessionKeys  The sessions' row keys.
             * @return list<int>
             */
            #[\Override]
            public function listWithAttendance(array $sessionKeys): array
            {
                return array_values(array_intersect($sessionKeys, $this->held));
            }
        });
        $before = $this->teachersOf([$run[1]])[0];

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$run[0]->public_id, ['note' => 'Bring gloves.', 'range' => 'allSessions'], $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/sessions/'.$run[0]->public_id.'/instructors', ['personIds' => [$teacher->public_id], 'range' => 'allSessions'], $as)->assertStatus(200);

        $this->assertSame(['Bring gloves.', null, 'Bring gloves.'], array_map(fn (Session $session): ?string => $this->fresh($session)->note, $run));
        $this->assertSame([[$teacher->id], $before, [$teacher->id]], $this->teachersOf($run));
    }

    public function test_instructors_of_all_events_leave_an_event_that_has_started(): void
    {
        $run = $this->classRunOf(3);
        $teacher = $this->people->person();
        $this->onProgramList($run[0], [$teacher]);
        $before = $this->teachersOf([$run[0]])[0];
        $this->travelTo($this->stored(Session::class)->whereKey($run[0]->id)->sole()->starts_at->addHour());
        [, $as] = $this->namingAdmin();

        $this->callOperationFromRead('PUT', '/api/v1/sessions/'.$run[2]->public_id.'/instructors', ['personIds' => [$teacher->public_id], 'range' => 'allSessions'], $as)->assertStatus(200);

        $this->assertSame([$before, [$teacher->id], [$teacher->id]], $this->teachersOf($run));
    }

    public function test_an_event_that_keeps_a_repeat_with_no_other_event_yet_takes_the_two_ranges_of_an_edit_and_of_its_instructors(): void
    {
        [, $as] = $this->namingAdmin();
        [$session] = $this->repeated($this->sessions->event('Range season', [$this->ground->category()], self::elsewhere(), $this->at(2), ['registration' => SessionRegistration::None]), ['frequency' => 'yearly']);
        $this->assertNotNull($this->fresh($session)->recurrence);
        $this->assertSame(0, $this->stored(Session::class)->where('first_of_run_session_id', $session->id)->count(), 'A run of one.');
        $host = $this->people->person();

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, ['note' => 'Range season, renamed', 'range' => 'allSessions'], $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/sessions/'.$session->public_id.'/instructors', ['personIds' => [$host->public_id], 'range' => 'thisAndFollowing'], $as)->assertStatus(200);

        $this->assertSame('Range season, renamed', $this->noteOf($session));
        $this->assertSame([[$host->id]], $this->teachersOf([$session]));
    }

    /**
     * An admin who runs sessions and may see each person they name, and the header that names them.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function namingAdmin(): array
    {
        return $this->signedIn([...self::everyPermissionOf([Area::Events]), Permission::MembersPersonView]);
    }

    /**
     * A run of a session of an event made by a weekly repeat through the API, from two days on, its first session first.
     *
     * @param  int  $count  How many sessions it holds, its first among them.
     * @param  bool  $publish  Whether it is published.
     * @return list<Session>
     */
    private function runOf(int $count, bool $publish = true): array
    {
        $first = $this->sessions->event('Range night', [$this->ground->category()], self::elsewhere(), $this->at(2), ['registration' => SessionRegistration::None], publish: $publish);

        return $this->repeated($first, ['frequency' => 'weekly', 'count' => $count]);
    }

    /**
     * A run of a published session made by a weekly repeat through the API, from two days on, its first session first.
     *
     * @param  int  $count  How many sessions it holds, its first among them.
     * @return list<Session>
     */
    private function classRunOf(int $count): array
    {
        $program = $this->ground->membersProgram($this->money(2500), 4);
        $first = $this->sessions->event('Range class', [$this->ground->category()], self::elsewhere(), $this->at(2), ['programId' => $program->id]);

        return $this->repeated($first, ['frequency' => 'weekly', 'count' => $count]);
    }

    /**
     * A session repeated through the API, and the run it makes, its first session first.
     *
     * @param  Session  $first  The session.
     * @param  array<string, mixed>  $recurrence  The recurrence as the repeat takes it.
     * @return list<Session>
     */
    private function repeated(Session $first, array $recurrence): array
    {
        [, $as] = $this->admin();
        $this->callOperation('POST', '/api/v1/sessions/'.$first->public_id.'/repeat', ['recurrence' => $recurrence], [...$as, 'Idempotency-Key' => 'repeat-'.self::idempotencyKey()])->assertStatus(201);

        return [$this->fresh($first), ...$this->stored(Session::class)->where('first_of_run_session_id', $first->id)->orderBy('id')->get()->all()];
    }

    /**
     * The note of a session, read again.
     *
     * @param  Session  $session  The session.
     */
    private function noteOf(Session $session): ?string
    {
        return $this->fresh($session)->note;
    }

    /**
     * Who teaches each session, by their row keys, ascending.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return list<list<int>>
     */
    private function teachersOf(array $sessions): array
    {
        return array_map(fn (Session $session): array => array_values(array_map(intval(...), $this->stored(SessionInstructor::class)->where('session_id', $session->id)->orderBy('person_id')->pluck('person_id')->all())), $sessions);
    }

    /**
     * What a session's registrations open with no place: a window from so long before the session, a quarter of
     * an hour after, and an outside door that waits.
     *
     * @param  int  $before  The seconds before the session.
     * @return array<string, mixed>
     */
    private static function window(int $before): array
    {
        return ['areaIds' => [], 'tools' => [], 'startsBeforeSeconds' => $before, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true];
    }

    /**
     * How long before each session its window opens, as stored.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return list<int>
     */
    private function windowsOf(array $sessions): array
    {
        return array_map(fn (Session $session): int => $this->fresh($session)->access_starts_before_seconds, $sessions);
    }

    /**
     * The `session.changed` hooks announced since the record was emptied: each session's public id and the fields it says changed.
     *
     * @return list<array{0: string, 1: list<string>}>
     */
    private function changes(): array
    {
        $changes = [];
        foreach ($this->hooks->announced as [$name, $about, $fields]) {
            if ($name === HookName::SessionChanged) {
                $changes[] = [(string) $about['sessionId'], $fields];
            }
        }

        return $changes;
    }
}

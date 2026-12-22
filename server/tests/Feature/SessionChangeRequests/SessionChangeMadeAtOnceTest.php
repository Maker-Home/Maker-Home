<?php

declare(strict_types=1);

namespace Tests\Feature\SessionChangeRequests;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\CredentialType;
use App\Enums\SessionChangeRequests\SessionChangeRequestState;
use App\Enums\Sessions\ProgramAudience;
use App\Models\People\Person;
use App\Models\SessionChangeRequests\SessionChangeRequest;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionArea;
use App\Services\SessionChangeRequests\SessionChangedByInstructorNotice;
use App\Services\SessionChangeRequests\SessionSignUps;
use App\Support\Api\Caller;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\FirstParty\MarkedFrontends;

/**
 * An instructor moves or cancels a class themselves while nobody is signed up for it (docs/design.md
 * EVT-11, EVT-25): the critical test set of who may cancel a class without an admin. While the class has
 * no registration that is not canceled, the move or the cancel is made at once by the code an approval
 * runs, the request is answered approved and automatic with nobody who decided it, and the audit and the
 * hooks name the instructor; a confirmed registration, or one awaiting payment, makes the request wait as
 * before, and a reason is then needed. A person who does not teach the class, one with no live second
 * factor, a personal token and a key change nothing. A move made at once is bounded as an instructor's own
 * scheduling is, and a double booking is refused, carrying what it clashes with, until it is allowed. A
 * request that was waiting is withdrawn by a change made at once. The events role is told once, and the
 * instructor is not. The event's answer says, to its instructor alone, whether a request would be made at
 * once now, and works it out for a page in a fixed number of statements; it says so to an instructor
 * outside the class's audience too. Each change made at once counts toward the classes a person schedules
 * in a day, and a request that waits is neither counted nor refused for it. A change to a class that has
 * started waits for an admin. A double booking names a draft only to a person who may read every session.
 */
final class SessionChangeMadeAtOnceTest extends SessionChangeRequestsTestCase
{
    /** The statements made since the test began listening. */
    private int $statements = 0;

    /** Whether the test listens to the statements made. */
    private bool $listening = false;

    public function test_a_move_and_a_cancel_are_made_at_once_while_nobody_is_signed_up_and_name_the_instructor(): void
    {
        [$moved, $teacher] = $this->taughtClass(10, signedUp: false);
        $area = $this->ground->area();

        $response = $this->ask($moved, $this->moveBody($moved, 3, $area->id), $this->signedIn(person: $teacher)[1])->assertStatus(201)
            ->assertJsonPath('state', 'approved')->assertJsonPath('automatic', true)->assertJsonPath('requestedBy.id', $teacher->public_id)->assertJsonMissingPath('decidedBy');
        $this->assertNotNull($response->json('decidedAt'));

        $stored = $this->stored(Session::class)->whereKey($moved->id)->sole();
        $this->assertTrue($stored->starts_at->equalTo($moved->starts_at->addDays(3)));
        $this->assertSame([$area->key, 'I am away that week.'], [$this->firstAreaKey($stored), $stored->move_reason]);
        $this->assertSame([$teacher->public_id], DB::table('hook_outbox')->where('name', HookName::SessionChanged->value)->whereRaw("ids->>'sessionId' = ?", [$moved->public_id])->pluck('caused_by_person')->all(), 'Announced as the instructor\'s own move.');
        $this->assertGreaterThan(0, DB::table('audit_entries')->where('record_type', 'session')->where('record_public_id', $moved->public_id)->where('operation_id', 'requestSessionChange')->where('actor_person_id', $teacher->public_id)->count(), 'The class\'s history names the instructor.');
        $request = $this->stored(SessionChangeRequest::class)->where('public_id', (string) $response->json('id'))->sole();
        $this->assertSame([SessionChangeRequestState::Approved, null], [$request->state, $request->decided_by_person_id]);
        $this->assertSame([], $this->noticesOf($request->public_id), 'The instructor is told nothing of their own change.');

        [$canceled, $canceledTeacher] = $this->taughtClass(12, signedUp: false);
        $this->ask($canceled, ['type' => 'cancel', 'reason' => 'I broke my wrist.'], $this->signedIn(person: $canceledTeacher)[1])->assertStatus(201)
            ->assertJsonPath('state', 'approved')->assertJsonPath('automatic', true);
        $stored = $this->stored(Session::class)->whereKey($canceled->id)->sole();
        $this->assertNotNull($stored->canceled_at);
        $this->assertSame('I broke my wrist.', $stored->cancel_reason);
        $this->assertSame([$canceledTeacher->public_id], DB::table('hook_outbox')->where('name', HookName::SessionCanceled->value)->whereRaw("ids->>'sessionId' = ?", [$canceled->public_id])->pluck('caused_by_person')->all());
    }

    public function test_a_request_waits_with_a_confirmed_registration_or_one_awaiting_payment_and_is_made_at_once_once_the_only_one_is_canceled(): void
    {
        [$confirmed, $teacher] = $this->taughtClass();
        $this->ask($confirmed, ['type' => 'cancel', 'reason' => 'I have to be away.'], $this->signedIn(person: $teacher)[1])->assertStatus(201)
            ->assertJsonPath('state', 'pending')->assertJsonPath('automatic', false);
        $this->assertNull($this->stored(Session::class)->whereKey($confirmed->id)->sole()->canceled_at);

        $awaiting = $this->membersClass(seats: 4, price: 2500);
        $awaitingTeacher = $this->people->withSignIn();
        $this->teach($awaiting, [$awaitingTeacher]);
        $registration = $this->registrations->registered($awaiting, $this->member('pending'))->registrations[0];
        $this->assertNull($registration->confirmed_at, 'It awaits payment.');
        $this->ask($awaiting, ['type' => 'cancel', 'reason' => 'I have to be away.'], $this->signedIn(person: $awaitingTeacher)[1])->assertStatus(201)->assertJsonPath('state', 'pending');
        $this->assertNull($this->stored(Session::class)->whereKey($awaiting->id)->sole()->canceled_at);

        [$emptied, $emptiedTeacher] = $this->taughtClass(signedUp: false);
        $only = $this->registered($emptied);
        $this->registrations->canceled($only, $this->stored(Person::class)->whereKey($only->person_id)->sole());
        $this->ask($emptied, ['type' => 'cancel', 'reason' => 'I have to be away.'], $this->signedIn(person: $emptiedTeacher)[1])->assertStatus(201)->assertJsonPath('automatic', true);
        $this->assertNotNull($this->stored(Session::class)->whereKey($emptied->id)->sole()->canceled_at);
    }

    public function test_another_classes_instructor_no_live_second_factor_a_personal_token_and_a_key_change_nothing(): void
    {
        [$session, $teacher] = $this->taughtClass(signedUp: false);
        [, $siblingTeacher] = $this->taughtClass(programId: $this->programOf($session)->public_id, signedUp: false);
        $body = ['type' => 'cancel', 'reason' => 'I have to be away.'];

        $this->answered($this->ask($session, $body, $this->signedIn(person: $siblingTeacher)[1]), 403, 'another class of the program')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->ask($session, $body, $this->callers->signedIn($teacher, secondFactor: false)['headers']), 403, 'no live second factor')->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertInstanceOf(Refusal::class, $this->app->make(Authorizer::class)->checkRecord(new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId()), Permission::EventsSessionChangeRequestMineCreate, $session));

        $this->assertNull($this->stored(Session::class)->whereKey($session->id)->sole()->canceled_at, 'Nothing was canceled.');
        $this->assertSame(0, $this->stored(SessionChangeRequest::class)->where('session_id', $session->id)->count());
    }

    public function test_a_move_made_at_once_is_bounded_as_an_instructors_own_scheduling_is(): void
    {
        [$session, $teacher] = $this->taughtClass(signedUp: false);
        [, $as] = $this->signedIn(person: $teacher);
        $move = fn (array $times): array => ['type' => 'move', 'reason' => 'I am away that week.', ...$this->inSessionArea($session, $times)];

        $this->ask($session, $move(['startsAt' => self::iso($this->at(366))]), $as)
            ->assertStatus(400)->assertJsonPath('error.fields', ['startsAt' => 'A class you schedule starts at most a year ahead.']);
        $this->ask($session, $move(['startsAt' => self::iso($session->starts_at->addDay()), 'endsAt' => self::iso($session->starts_at->addDays(2))]), $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['endsAt']]]);

        $this->assertTrue($this->stored(Session::class)->whereKey($session->id)->sole()->starts_at->equalTo($session->starts_at), 'Nothing was moved.');
        $this->assertSame(0, $this->stored(SessionChangeRequest::class)->where('session_id', $session->id)->count());
    }

    public function test_a_double_booking_made_at_once_is_refused_carrying_the_clash_until_it_is_allowed_and_is_not_read_while_somebody_is_signed_up(): void
    {
        [$session, $teacher] = $this->taughtClass(10, signedUp: false);
        [, $as] = $this->signedIn(person: $teacher);
        $area = $this->ground->area();
        $this->sessions->event('Another class', [$this->category], SessionFixture::area($area), $session->starts_at->addDays(3)->toDateTimeImmutable(), ['programId' => $this->ground->membersProgram($this->money(0), 10)->id, 'audience' => ProgramAudience::Members]);
        $body = $this->moveBody($session, 3, $area->id);

        $this->ask($session, $body, $as)->assertStatus(409)->assertJsonPath('error.code', 'areaClash')->assertJsonStructure(['error' => ['fields' => ['areas']]]);
        $this->assertStringContainsString(' is held then by ', (string) $this->ask($session, $body, $as)->json('error.message'));
        $this->assertTrue($this->stored(Session::class)->whereKey($session->id)->sole()->starts_at->equalTo($session->starts_at), 'Nothing was moved.');
        $this->assertSame(0, $this->stored(SessionChangeRequest::class)->where('session_id', $session->id)->count());

        $this->ask($session, [...$body, 'allowDoubleBooking' => true], $as)->assertStatus(201)->assertJsonPath('automatic', true);
        $this->assertTrue($this->stored(Session::class)->whereKey($session->id)->sole()->starts_at->equalTo($session->starts_at->addDays(3)));

        [$taken, $takenTeacher] = $this->taughtClass(10);
        $this->ask($taken, $this->moveBody($taken, 3, $area->id), $this->signedIn(person: $takenTeacher)[1])->assertStatus(201)->assertJsonPath('state', 'pending');
    }

    public function test_a_waiting_request_is_withdrawn_by_a_change_made_at_once(): void
    {
        [$session, $teacher] = $this->taughtClass(10, signedUp: false);
        [, $as] = $this->signedIn(person: $teacher);
        $registration = $this->registered($session);
        $waiting = (string) $this->ask($session, ['type' => 'cancel', 'reason' => 'I have to be away.'], $as)->assertStatus(201)->assertJsonPath('state', 'pending')->json('id');
        $this->registrations->canceled($registration, $this->stored(Person::class)->whereKey($registration->person_id)->sole());

        $this->ask($session, $this->moveBody($session, 3), $as)->assertStatus(201)->assertJsonPath('automatic', true);

        $withdrawn = $this->stored(SessionChangeRequest::class)->where('public_id', $waiting)->sole();
        $this->assertSame([SessionChangeRequestState::Withdrawn, null], [$withdrawn->state, $withdrawn->decided_by_person_id]);
        $this->assertSame([], $this->noticesOf($waiting));
    }

    public function test_a_reason_is_needed_while_somebody_is_signed_up_and_a_cancel_or_a_published_move_made_at_once_still_says_why(): void
    {
        [$signedUp, $teacher] = $this->taughtClass();
        [$empty, $emptyTeacher] = $this->taughtClass(signedUp: false);
        $before = $this->stored(SessionChangeRequest::class)->count();

        $this->ask($signedUp, ['type' => 'cancel'], $this->signedIn(person: $teacher)[1])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.fields', ['reason' => 'Somebody is signed up for this class, so an admin decides: say why, for the admin.']);
        [, $asEmpty] = $this->signedIn(person: $emptyTeacher);
        $this->ask($empty, ['type' => 'cancel'], $asEmpty)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $move = $this->moveBody($empty, 3);
        unset($move['reason']);
        $this->ask($empty, $move, $asEmpty)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);

        $this->assertSame($before, $this->stored(SessionChangeRequest::class)->count());
        $this->assertNull($this->stored(Session::class)->whereKey($empty->id)->sole()->canceled_at);
    }

    public function test_the_events_role_is_told_once_of_each_and_the_instructor_and_nobody_else_is(): void
    {
        $this->app->make(MarkedFrontends::class)->onFile('https://members.example.org');
        $holder = $this->sessionsRoleHolder();
        [$moved, $teacher] = $this->taughtClass(10, signedUp: false);
        $area = $this->ground->area('Wood shop');
        $ids = [(string) $this->ask($moved, $this->moveBody($moved, 3, $area->id), $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id')];
        [$canceled, $canceledTeacher] = $this->taughtClass(12, signedUp: false);
        $ids[] = (string) $this->ask($canceled, ['type' => 'cancel', 'reason' => 'I broke my wrist.'], $this->signedIn(person: $canceledTeacher)[1])->assertStatus(201)->json('id');
        $sentBefore = count($this->notifier->sent);

        $this->assertSame(2, $this->sendChangeNotices($ids));
        $this->assertSame(0, $this->sendChangeNotices($ids), 'Each is pushed once.');

        $sent = array_slice($this->notifier->sent, $sentBefore);
        $toHolder = static fn (string $key): array => array_values(array_filter($sent, static fn (array $one): bool => $one['key'] === $key && $one['target']->recipient->person?->id === $holder->id));
        $this->assertCount(1, $toHolder(SessionChangedByInstructorNotice::MOVED));
        $this->assertCount(1, $toHolder(SessionChangedByInstructorNotice::CANCELED));
        $values = $toHolder(SessionChangedByInstructorNotice::MOVED)[0]['target']->parameters;
        $this->assertSame([$teacher->display_name, $area->name, 'https://members.example.org/admin/sessions/'.$moved->public_id], [$values['person'], $values['area'], $values['link']]);
        $this->assertSame([], array_values(array_filter($sent, static fn (array $one): bool => ! in_array($one['key'], [SessionChangedByInstructorNotice::MOVED, SessionChangedByInstructorNotice::CANCELED], true))), 'Nobody is registered, so nobody else is told anything.');
        $this->assertSame([], array_values(array_filter($sent, static fn (array $one): bool => in_array($one['target']->recipient->person?->id, [$teacher->id, $canceledTeacher->id], true))), 'The instructor is not told of their own change.');
    }

    public function test_the_events_answer_says_to_its_instructor_alone_whether_a_request_would_be_made_at_once(): void
    {
        // A member, so the class for members is answered whole to them.
        $session = $this->aClass(5);
        $teacher = $this->member(null);
        $this->teach($session, [$teacher]);
        [, $as] = $this->signedIn(person: $teacher);
        $read = fn (array $headers): mixed => $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $headers)->assertStatus(200)->json('yours.mayMoveOrCancel');

        $this->assertTrue($read($as), 'Nobody is signed up.');
        $this->assertFalse($read($this->signedIn(person: $this->member(null))[1]), 'A member who does not teach it.');
        $this->assertTrue($read($this->signedInWithPersonalToken(person: $teacher)[1]), 'A personal token of the teacher, who has a factor set up.');
        $this->assertFalse($read($this->callers->signedIn($teacher, secondFactor: false)['headers']), 'No live second factor.');
        $registration = $this->registered($session);
        $this->assertFalse($read($as), 'Somebody is signed up.');
        $this->registrations->canceled($registration, $this->stored(Person::class)->whereKey($registration->person_id)->sole());
        $this->assertTrue($read($as), 'The only registration is canceled.');
        $this->ask($session, ['type' => 'cancel', 'reason' => 'I have to be away.'], $as)->assertStatus(201);
        $this->assertFalse($read($as), 'It is canceled.');
    }

    public function test_the_page_of_the_calendar_works_it_out_for_ten_classes_in_the_statements_of_one(): void
    {
        $teacher = $this->member(null);
        [, $as] = $this->signedIn(person: $teacher);
        [, $asOther] = $this->signedIn(person: $this->member(null));
        $page = '/api/v1/sessions?from='.CarbonImmutable::now()->utc()->subDay()->format('Y-m-d').'&until='.CarbonImmutable::now()->utc()->addDays(60)->format('Y-m-d').'&categoryId='.$this->category->id;
        $cost = function () use ($page, $as, $asOther): array {
            $mine = $this->statementsOf(fn (): mixed => $this->callOperation('GET', $page, headers: $as)->assertStatus(200)->json('items.*.yours.mayMoveOrCancel'));
            $theirs = $this->statementsOf(fn (): mixed => $this->callOperation('GET', $page, headers: $asOther)->assertStatus(200)->json('items.*.yours.mayMoveOrCancel'));

            return [$mine[0] - $theirs[0], $mine[1], $theirs[1]];
        };
        $sessions = [];
        for ($day = 4; $day < 14; $day++) {
            $session = $this->aClass($day);
            $this->teach($session, [$teacher]);
            if ($day % 2 === 0 && $day > 4) {
                $this->registered($session);
            }
            $sessions[] = $session->id;
            if ($day === 4) {
                $this->callOperation('GET', $page, headers: $as)->assertStatus(200);
                $one = $cost();
            }
        }
        $ten = $cost();
        $signUps = $this->app->make(SessionSignUps::class);

        $this->assertSame([true, true, false, true, false, true, false, true, false, true], $ten[1]);
        $this->assertSame(array_fill(0, 10, false), $ten[2], 'Never worked out for a caller who may make no request.');
        $this->assertSame($one[0], $ten[0], 'A page of ten costs the instructor what a page of one does, beyond what anyone\'s costs.');
        $this->assertSame($this->statementsOf(static fn (): array => $signUps->signedUpAt([$sessions[0]]))[0], $this->statementsOf(static fn (): array => $signUps->signedUpAt($sessions))[0], 'Who signed up at ten classes costs what one does.');
    }

    public function test_each_change_made_at_once_counts_toward_the_classes_a_person_schedules_in_a_day_and_a_request_that_waits_is_never_refused_for_it(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SessionScheduling), 2);
        [$waits, $teacher] = $this->taughtClass(10);
        [, $as] = $this->signedIn(person: $teacher);
        [$session] = $this->taughtClass(11, signedUp: false);
        $this->teach($session, [$teacher]);

        $this->ask($waits, $this->moveBody($waits, 3), $as)->assertStatus(201)->assertJsonPath('state', 'pending');
        $this->ask($session, $this->moveBody($session, 3), $as)->assertStatus(201)->assertJsonPath('automatic', true);
        $this->ask($session, $this->moveBody($session, 1), $as)->assertStatus(201)->assertJsonPath('automatic', true);
        $refused = $this->ask($session, ['type' => 'cancel', 'reason' => 'I have to be away.'], $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertGreaterThan(3600, (int) $refused->headers->get('Retry-After'), 'The wait is what is left of the day.');
        $this->assertNull($this->stored(Session::class)->whereKey($session->id)->sole()->canceled_at);

        $id = (string) $this->stored(SessionChangeRequest::class)->where('session_id', $waits->id)->sole()->public_id;
        $this->callOperationFromRead('DELETE', '/api/v1/sessionChangeRequests/'.$id, headers: $as)->assertStatus(200)->assertJsonPath('state', 'withdrawn');
        $this->ask($waits, $this->moveBody($waits, 4), $as)->assertStatus(201)->assertJsonPath('state', 'pending');
    }

    public function test_a_change_to_a_class_that_has_started_waits_for_an_admin(): void
    {
        $session = $this->aClass(3);
        $teacher = $this->member(null);
        $this->teach($session, [$teacher]);
        $areaBefore = $this->firstAreaKey($session);
        $other = $this->ground->area('Another room '.$this->unknownId()->value);
        $this->travelTo($session->starts_at->addMinutes(10));
        [, $as] = $this->signedIn(person: $teacher);

        $this->assertFalse($this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->json('yours.mayMoveOrCancel'));
        $this->ask($session, ['type' => 'cancel'], $as)->assertStatus(400)
            ->assertJsonPath('error.fields', ['reason' => 'This class has started, so an admin decides: say why, for the admin.']);
        $this->ask($session, ['type' => 'move', 'reason' => 'The room is too small.', 'startsAt' => self::iso($session->starts_at), 'areas' => [['areaId' => $other->id]]], $as)->assertStatus(201)
            ->assertJsonPath('state', 'pending')->assertJsonPath('automatic', false);

        $stored = $this->stored(Session::class)->whereKey($session->id)->sole();
        $this->assertSame($areaBefore, $this->firstAreaKey($stored), 'The class is where it was until an admin decides.');
        $this->assertNull($stored->canceled_at);
    }

    public function test_a_move_made_at_once_applies_its_areas_whole_with_their_parts(): void
    {
        [$session, $teacher] = $this->taughtClass(10, signedUp: false);
        $classroom = $this->ground->area('Classroom '.$this->unknownId()->value);
        $shop = $this->ground->area('Shop '.$this->unknownId()->value);
        $start = $session->starts_at->addDays(2);
        $hour = $start->addHour();

        $response = $this->ask($session, ['type' => 'move', 'reason' => 'Two rooms suit it.', 'startsAt' => self::iso($start), 'areas' => [
            ['areaId' => $classroom->id, 'startsAt' => self::iso($start), 'endsAt' => self::iso($hour)],
            ['areaId' => $shop->id],
        ]], $this->signedIn(person: $teacher)[1])->assertStatus(201)->assertJsonPath('automatic', true);

        $response->assertJsonPath('move.areas.0.area.id', $classroom->id)->assertJsonPath('move.areas.0.endsAt', self::iso($hour))
            ->assertJsonPath('move.areas.1.area.id', $shop->id)->assertJsonPath('move.areas.1.startsAt', null);
        $rows = $this->stored(SessionArea::class)->where('session_id', $session->id)->orderBy('position')->get()->all();
        $this->assertSame([[$classroom->key, self::iso($start), self::iso($hour)], [$shop->key, null, null]], array_map(static fn (SessionArea $row): array => [$row->area_id, $row->starts_at === null ? null : self::iso($row->starts_at), $row->ends_at === null ? null : self::iso($row->ends_at)], $rows), 'Applied as asked.');
    }

    public function test_a_double_booking_names_a_draft_or_a_private_event_only_to_a_person_who_may_read_every_event(): void
    {
        [$session, $teacher] = $this->taughtClass(10, signedUp: false);
        $area = $this->ground->area();
        $start = $session->starts_at->addDays(3)->toDateTimeImmutable();
        $this->sessions->event('Board vote about a member', [$this->category], SessionFixture::area($area), $start, publish: false);
        $body = $this->moveBody($session, 3, $area->id);

        $hidden = (string) $this->ask($session, $body, $this->signedIn(person: $teacher)[1])->assertStatus(409)->assertJsonPath('error.code', 'areaClash')->json('error.message');
        $this->assertStringContainsString(' is held then by another event, from ', $hidden);
        $this->assertStringNotContainsString('Board vote', $hidden);

        [$admin, $asAdmin] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $this->teach($session, [$teacher, $admin]);
        $this->assertStringContainsString('Board vote about a member', (string) $this->ask($session, $body, $asAdmin)->assertStatus(409)->json('error.message'));
    }

    public function test_an_instructor_outside_the_audience_of_the_class_is_told_what_concerns_teaching_it(): void
    {
        [$session, $teacher] = $this->taughtClass(5, signedUp: false);
        [, $as] = $this->signedIn(person: $teacher);

        $read = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('yours.mayMoveOrCancel', true)->assertJsonPath('yours.mayRegister', false);
        $this->assertNotNull($read->json('yours.missing'), 'Registering is refused as for anyone outside the audience.');
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $this->signedIn(person: $this->people->withSignIn())[1])->assertStatus(200)
            ->assertJsonPath('yours.mayMoveOrCancel', false)->assertJsonPath('yours.missing.code', 'audienceExcludes');
    }

    /**
     * How many statements a call makes, and what it answered.
     *
     * @param  \Closure(): mixed  $call  The call.
     * @return array{0: int, 1: mixed}
     */
    private function statementsOf(\Closure $call): array
    {
        if (! $this->listening) {
            DB::listen(function (): void {
                $this->statements++;
            });
            $this->listening = true;
        }
        $start = $this->statements;
        $response = $call();

        return [$this->statements - $start, $response];
    }
}

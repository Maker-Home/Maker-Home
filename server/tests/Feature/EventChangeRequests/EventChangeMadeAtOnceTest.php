<?php

declare(strict_types=1);

namespace Tests\Feature\EventChangeRequests;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\CredentialType;
use App\Enums\EventChangeRequests\EventChangeRequestState;
use App\Enums\Events\EventAudience;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Models\Events\Event;
use App\Models\Events\EventMeetingArea;
use App\Models\People\Person;
use App\Services\EventChangeRequests\ClassChangedByInstructorNotice;
use App\Services\EventChangeRequests\ClassSignUps;
use App\Support\Api\Caller;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;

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
 * in a day, and a request that waits is neither counted nor refused for it. A change that would remove or move a meeting that has
 * started, change the area of a class with one, or cancel a class with one, waits for an admin. A double booking names a draft only to a person
 * who may read every event.
 */
final class EventChangeMadeAtOnceTest extends EventChangeRequestsTestCase
{
    /** The statements made since the test began listening. */
    private int $statements = 0;

    /** Whether the test listens to the statements made. */
    private bool $listening = false;

    public function test_a_move_and_a_cancel_are_made_at_once_while_nobody_is_signed_up_and_name_the_instructor(): void
    {
        [$moved, $teacher] = $this->taughtClass(10, signedUp: false);
        $area = $this->ground->area();
        $meeting = $this->meetings($moved)[0];

        $response = $this->ask($moved, $this->moveBody($moved, 3, $area->id), $this->signedIn(person: $teacher)[1])->assertStatus(201)
            ->assertJsonPath('state', 'approved')->assertJsonPath('automatic', true)->assertJsonPath('requestedBy.id', $teacher->public_id)->assertJsonMissingPath('decidedBy');
        $this->assertNotNull($response->json('decidedAt'));

        $this->assertTrue($this->meetings($moved)[0]->starts_at->equalTo($meeting->starts_at->addDays(3)));
        $stored = $this->stored(Event::class)->whereKey($moved->id)->sole();
        $this->assertSame([$area->key, 'I am away that week.'], [$this->firstAreaKey($stored), $stored->move_reason]);
        $this->assertSame([$teacher->public_id], DB::table('hook_outbox')->where('name', HookName::EventChanged->value)->whereRaw("ids->>'eventId' = ?", [$moved->public_id])->pluck('caused_by_person')->all(), 'Announced as the instructor\'s own move.');
        $this->assertGreaterThan(0, DB::table('audit_entries')->where('record_type', 'event')->where('record_public_id', $moved->public_id)->where('operation_id', 'requestEventChange')->where('actor_person_id', $teacher->public_id)->count(), 'The class\'s history names the instructor.');
        $request = $this->stored(EventChangeRequest::class)->where('public_id', (string) $response->json('id'))->sole();
        $this->assertSame([EventChangeRequestState::Approved, null], [$request->state, $request->decided_by_person_id]);
        $this->assertSame([], $this->noticesOf($request->public_id), 'The instructor is told nothing of their own change.');

        [$canceled, $canceledTeacher] = $this->taughtClass(12, signedUp: false);
        $this->ask($canceled, ['type' => 'cancel', 'reason' => 'I broke my wrist.'], $this->signedIn(person: $canceledTeacher)[1])->assertStatus(201)
            ->assertJsonPath('state', 'approved')->assertJsonPath('automatic', true);
        $stored = $this->stored(Event::class)->whereKey($canceled->id)->sole();
        $this->assertNotNull($stored->canceled_at);
        $this->assertSame('I broke my wrist.', $stored->cancel_reason);
        $this->assertSame([$canceledTeacher->public_id], DB::table('hook_outbox')->where('name', HookName::EventCanceled->value)->whereRaw("ids->>'eventId' = ?", [$canceled->public_id])->pluck('caused_by_person')->all());
    }

    public function test_a_request_waits_with_a_confirmed_registration_or_one_awaiting_payment_and_is_made_at_once_once_the_only_one_is_canceled(): void
    {
        [$confirmed, $teacher] = $this->taughtClass();
        $this->ask($confirmed, ['type' => 'cancel', 'reason' => 'I have to be away.'], $this->signedIn(person: $teacher)[1])->assertStatus(201)
            ->assertJsonPath('state', 'pending')->assertJsonPath('automatic', false);
        $this->assertNull($this->stored(Event::class)->whereKey($confirmed->id)->sole()->canceled_at);

        $awaiting = $this->membersClass(seats: 4, price: 2500);
        $awaitingTeacher = $this->people->withSignIn();
        $this->teach($awaiting, [$awaitingTeacher]);
        $registration = $this->registrations->registered($awaiting, $this->member('pending'))->registrations[0];
        $this->assertNull($registration->confirmed_at, 'It awaits payment.');
        $this->ask($awaiting, ['type' => 'cancel', 'reason' => 'I have to be away.'], $this->signedIn(person: $awaitingTeacher)[1])->assertStatus(201)->assertJsonPath('state', 'pending');
        $this->assertNull($this->stored(Event::class)->whereKey($awaiting->id)->sole()->canceled_at);

        [$emptied, $emptiedTeacher] = $this->taughtClass(signedUp: false);
        $only = $this->registered($emptied);
        $this->registrations->canceled($only, $this->stored(Person::class)->whereKey($only->person_id)->sole());
        $this->ask($emptied, ['type' => 'cancel', 'reason' => 'I have to be away.'], $this->signedIn(person: $emptiedTeacher)[1])->assertStatus(201)->assertJsonPath('automatic', true);
        $this->assertNotNull($this->stored(Event::class)->whereKey($emptied->id)->sole()->canceled_at);
    }

    public function test_another_classes_instructor_no_live_second_factor_a_personal_token_and_a_key_change_nothing(): void
    {
        [$event, $teacher] = $this->taughtClass(signedUp: false);
        [, $siblingTeacher] = $this->taughtClass(courseId: $this->courseOf($event)->public_id, signedUp: false);
        $body = ['type' => 'cancel', 'reason' => 'I have to be away.'];

        $this->answered($this->ask($event, $body, $this->signedIn(person: $siblingTeacher)[1]), 403, 'another class of the course')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->ask($event, $body, $this->callers->signedIn($teacher, secondFactor: false)['headers']), 403, 'no live second factor')->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertInstanceOf(Refusal::class, $this->app->make(Authorizer::class)->checkRecord(new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId()), Permission::EventsEventChangeRequestMineCreate, $event));

        $this->assertNull($this->stored(Event::class)->whereKey($event->id)->sole()->canceled_at, 'Nothing was canceled.');
        $this->assertSame(0, $this->stored(EventChangeRequest::class)->where('event_id', $event->id)->count());
    }

    public function test_a_move_made_at_once_is_bounded_as_an_instructors_own_scheduling_is(): void
    {
        [$event, $teacher] = $this->taughtClass(signedUp: false);
        [, $as] = $this->signedIn(person: $teacher);
        $meeting = $this->meetings($event)[0];
        $move = fn (array $meeting): array => ['type' => 'move', 'reason' => 'I am away that week.', 'meetings' => $this->inEventArea($event, [$meeting])];

        $this->ask($event, $move(['id' => $meeting->public_id, 'startsAt' => self::iso($this->at(366))]), $as)
            ->assertStatus(400)->assertJsonPath('error.fields', ['meetings.0.startsAt' => 'A class you schedule starts at most a year ahead.']);
        $this->ask($event, $move(['id' => $meeting->public_id, 'startsAt' => self::iso($meeting->starts_at->addDay()), 'endsAt' => self::iso($meeting->starts_at->addDays(2))]), $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['meetings.0.endsAt']]]);

        $this->assertTrue($this->meetings($event)[0]->starts_at->equalTo($meeting->starts_at), 'Nothing was moved.');
        $this->assertSame(0, $this->stored(EventChangeRequest::class)->where('event_id', $event->id)->count());
    }

    public function test_a_double_booking_made_at_once_is_refused_carrying_the_clash_until_it_is_allowed_and_is_not_read_while_somebody_is_signed_up(): void
    {
        [$event, $teacher] = $this->taughtClass(10, signedUp: false);
        [, $as] = $this->signedIn(person: $teacher);
        $meeting = $this->meetings($event)[0];
        $area = $this->ground->area();
        $this->events->event('Another class', [$this->category], EventFixture::area($area), $meeting->starts_at->addDays(3)->toDateTimeImmutable(), ['courseId' => $this->ground->membersCourse($this->money(0), 10)->id, 'audience' => EventAudience::Members]);
        $body = $this->moveBody($event, 3, $area->id);

        $this->ask($event, $body, $as)->assertStatus(409)->assertJsonPath('error.code', 'areaClash')->assertJsonStructure(['error' => ['fields' => ['meetings']]]);
        $this->assertStringContainsString(' is held then by ', (string) $this->ask($event, $body, $as)->json('error.message'));
        $this->assertTrue($this->meetings($event)[0]->starts_at->equalTo($meeting->starts_at), 'Nothing was moved.');
        $this->assertSame(0, $this->stored(EventChangeRequest::class)->where('event_id', $event->id)->count());

        $this->ask($event, [...$body, 'allowDoubleBooking' => true], $as)->assertStatus(201)->assertJsonPath('automatic', true);
        $this->assertTrue($this->meetings($event)[0]->starts_at->equalTo($meeting->starts_at->addDays(3)));

        [$taken, $takenTeacher] = $this->taughtClass(10);
        $this->ask($taken, $this->moveBody($taken, 3, $area->id), $this->signedIn(person: $takenTeacher)[1])->assertStatus(201)->assertJsonPath('state', 'pending');
    }

    public function test_a_waiting_request_is_withdrawn_by_a_change_made_at_once(): void
    {
        [$event, $teacher] = $this->taughtClass(10, signedUp: false);
        [, $as] = $this->signedIn(person: $teacher);
        $registration = $this->registered($event);
        $waiting = (string) $this->ask($event, ['type' => 'cancel', 'reason' => 'I have to be away.'], $as)->assertStatus(201)->assertJsonPath('state', 'pending')->json('id');
        $this->registrations->canceled($registration, $this->stored(Person::class)->whereKey($registration->person_id)->sole());

        $this->ask($event, $this->moveBody($event, 3), $as)->assertStatus(201)->assertJsonPath('automatic', true);

        $withdrawn = $this->stored(EventChangeRequest::class)->where('public_id', $waiting)->sole();
        $this->assertSame([EventChangeRequestState::Withdrawn, null], [$withdrawn->state, $withdrawn->decided_by_person_id]);
        $this->assertSame([], $this->noticesOf($waiting));
    }

    public function test_a_reason_is_needed_while_somebody_is_signed_up_and_a_cancel_or_a_published_move_made_at_once_still_says_why(): void
    {
        [$signedUp, $teacher] = $this->taughtClass();
        [$empty, $emptyTeacher] = $this->taughtClass(signedUp: false);
        $before = $this->stored(EventChangeRequest::class)->count();

        $this->ask($signedUp, ['type' => 'cancel'], $this->signedIn(person: $teacher)[1])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.fields', ['reason' => 'Somebody is signed up for this class, so an admin decides: say why, for the admin.']);
        [, $asEmpty] = $this->signedIn(person: $emptyTeacher);
        $this->ask($empty, ['type' => 'cancel'], $asEmpty)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $move = $this->moveBody($empty, 3);
        unset($move['reason']);
        $this->ask($empty, $move, $asEmpty)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);

        $this->assertSame($before, $this->stored(EventChangeRequest::class)->count());
        $this->assertNull($this->stored(Event::class)->whereKey($empty->id)->sole()->canceled_at);
    }

    public function test_the_events_role_is_told_once_of_each_and_the_instructor_and_nobody_else_is(): void
    {
        $this->settings->set(SystemSettings::FRONTEND_ADDRESS, 'https://members.example.org');
        $holder = $this->eventsRoleHolder();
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
        $this->assertCount(1, $toHolder(ClassChangedByInstructorNotice::MOVED));
        $this->assertCount(1, $toHolder(ClassChangedByInstructorNotice::CANCELED));
        $values = $toHolder(ClassChangedByInstructorNotice::MOVED)[0]['target']->parameters;
        $this->assertSame([$teacher->display_name, $area->name, 'https://members.example.org/admin/events/'.$moved->public_id], [$values['person'], $values['area'], $values['link']]);
        $this->assertSame([], array_values(array_filter($sent, static fn (array $one): bool => ! in_array($one['key'], [ClassChangedByInstructorNotice::MOVED, ClassChangedByInstructorNotice::CANCELED], true))), 'Nobody is registered, so nobody else is told anything.');
        $this->assertSame([], array_values(array_filter($sent, static fn (array $one): bool => in_array($one['target']->recipient->person?->id, [$teacher->id, $canceledTeacher->id], true))), 'The instructor is not told of their own change.');
    }

    public function test_the_events_answer_says_to_its_instructor_alone_whether_a_request_would_be_made_at_once(): void
    {
        // A member, so the class for members is answered whole to them.
        $event = $this->aClass(5);
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        [, $as] = $this->signedIn(person: $teacher);
        $read = fn (array $headers): mixed => $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $headers)->assertStatus(200)->json('yours.mayMoveOrCancel');

        $this->assertTrue($read($as), 'Nobody is signed up.');
        $this->assertFalse($read($this->signedIn(person: $this->member(null))[1]), 'A member who does not teach it.');
        $this->assertTrue($read($this->signedInWithPersonalToken(person: $teacher)[1]), 'A personal token of the teacher, who has a factor set up.');
        $this->assertFalse($read($this->callers->signedIn($teacher, secondFactor: false)['headers']), 'No live second factor.');
        $registration = $this->registered($event);
        $this->assertFalse($read($as), 'Somebody is signed up.');
        $this->registrations->canceled($registration, $this->stored(Person::class)->whereKey($registration->person_id)->sole());
        $this->assertTrue($read($as), 'The only registration is canceled.');
        $this->ask($event, ['type' => 'cancel', 'reason' => 'I have to be away.'], $as)->assertStatus(201);
        $this->assertFalse($read($as), 'It is canceled.');
    }

    public function test_the_page_of_the_calendar_works_it_out_for_ten_classes_in_the_statements_of_one(): void
    {
        $teacher = $this->member(null);
        [, $as] = $this->signedIn(person: $teacher);
        [, $asOther] = $this->signedIn(person: $this->member(null));
        $page = '/api/v1/events?from='.CarbonImmutable::now()->utc()->subDay()->format('Y-m-d').'&until='.CarbonImmutable::now()->utc()->addDays(60)->format('Y-m-d').'&categoryId='.$this->category->id;
        $cost = function () use ($page, $as, $asOther): array {
            $mine = $this->statementsOf(fn (): mixed => $this->callOperation('GET', $page, headers: $as)->assertStatus(200)->json('items.*.yours.mayMoveOrCancel'));
            $theirs = $this->statementsOf(fn (): mixed => $this->callOperation('GET', $page, headers: $asOther)->assertStatus(200)->json('items.*.yours.mayMoveOrCancel'));

            return [$mine[0] - $theirs[0], $mine[1], $theirs[1]];
        };
        $classes = [];
        for ($day = 4; $day < 14; $day++) {
            $class = $this->aClass($day);
            $this->teach($class, [$teacher]);
            if ($day % 2 === 0 && $day > 4) {
                $this->registered($class);
            }
            $classes[] = $class->id;
            if ($day === 4) {
                $this->callOperation('GET', $page, headers: $as)->assertStatus(200);
                $one = $cost();
            }
        }
        $ten = $cost();
        $signUps = $this->app->make(ClassSignUps::class);

        $this->assertSame([true, true, false, true, false, true, false, true, false, true], $ten[1]);
        $this->assertSame(array_fill(0, 10, false), $ten[2], 'Never worked out for a caller who may make no request.');
        $this->assertSame($one[0], $ten[0], 'A page of ten costs the instructor what a page of one does, beyond what anyone\'s costs.');
        $this->assertSame($this->statementsOf(static fn (): array => $signUps->signedUpAt([$classes[0]]))[0], $this->statementsOf(static fn (): array => $signUps->signedUpAt($classes))[0], 'Who signed up at ten classes costs what one does.');
    }

    public function test_each_change_made_at_once_counts_toward_the_classes_a_person_schedules_in_a_day_and_a_request_that_waits_is_never_refused_for_it(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::ClassScheduling), 2);
        [$waits, $teacher] = $this->taughtClass(10);
        [, $as] = $this->signedIn(person: $teacher);
        [$event] = $this->taughtClass(11, signedUp: false);
        $this->teach($event, [$teacher]);

        $this->ask($waits, $this->moveBody($waits, 3), $as)->assertStatus(201)->assertJsonPath('state', 'pending');
        $this->ask($event, $this->moveBody($event, 3), $as)->assertStatus(201)->assertJsonPath('automatic', true);
        $this->ask($event, $this->moveBody($event, 1), $as)->assertStatus(201)->assertJsonPath('automatic', true);
        $refused = $this->ask($event, ['type' => 'cancel', 'reason' => 'I have to be away.'], $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertGreaterThan(3600, (int) $refused->headers->get('Retry-After'), 'The wait is what is left of the day.');
        $this->assertNull($this->stored(Event::class)->whereKey($event->id)->sole()->canceled_at);

        $id = (string) $this->stored(EventChangeRequest::class)->where('event_id', $waits->id)->sole()->public_id;
        $this->callOperationFromRead('DELETE', '/api/v1/eventChangeRequests/'.$id, headers: $as)->assertStatus(200)->assertJsonPath('state', 'withdrawn');
        $this->ask($waits, $this->moveBody($waits, 4), $as)->assertStatus(201)->assertJsonPath('state', 'pending');
    }

    public function test_a_change_that_would_touch_a_meeting_that_has_started_waits_for_an_admin_and_one_that_keeps_it_is_made_at_once(): void
    {
        $event = $this->aClass(3, meetings: 2);
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        [$first, $second] = $this->meetings($event);
        $this->travelTo($first->starts_at->addMinutes(10));
        [, $as] = $this->signedIn(person: $teacher);
        $kept = ['id' => $first->public_id, 'startsAt' => self::iso($first->starts_at)];
        $move = fn (array $meetings): array => ['type' => 'move', 'reason' => 'I am away that week.', 'meetings' => $this->inEventArea($event, $meetings)];

        $this->assertFalse($this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)->json('yours.mayMoveOrCancel'));
        $this->ask($event, $move([$kept, ['id' => $second->public_id, 'startsAt' => self::iso($second->starts_at->addDay())]]), $as)->assertStatus(201)->assertJsonPath('automatic', true);
        $this->ask($event, ['type' => 'cancel'], $as)->assertStatus(400)
            ->assertJsonPath('error.fields', ['reason' => 'A meeting of this class has started, so an admin decides: say why, for the admin.']);
        $this->ask($event, ['type' => 'cancel', 'reason' => 'I have to be away.'], $as)->assertStatus(201)->assertJsonPath('state', 'pending');
        $this->ask($event, $move([['id' => $second->public_id, 'startsAt' => self::iso($second->starts_at->addDays(2))]]), $as)->assertStatus(409)->assertJsonPath('error.code', 'changeRequestPending');
        $this->ask($event, $move([['id' => $first->public_id, 'startsAt' => self::iso($first->starts_at->addDay())], ['id' => $second->public_id, 'startsAt' => self::iso($second->starts_at->addDays(2))]]), $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'changeRequestPending');

        $this->assertNull($this->stored(Event::class)->whereKey($event->id)->sole()->canceled_at);
        $this->assertSame(2, count($this->meetings($event)), 'The meeting that has started is still there.');
        $this->assertTrue($this->meetings($event)[0]->starts_at->equalTo($first->starts_at));
    }

    public function test_a_move_of_the_area_of_a_class_with_a_meeting_that_has_started_waits_for_an_admin_alone_or_with_the_meetings_still_to_come(): void
    {
        $event = $this->aClass(3, meetings: 2);
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        [$first, $second] = $this->meetings($event);
        $areaBefore = $this->firstAreaKey($event);
        $other = $this->ground->area('Another room '.$this->unknownId()->value);
        $this->travelTo($first->starts_at->addMinutes(10));
        [, $as] = $this->signedIn(person: $teacher);
        $in = [['areaId' => $other->id]];
        $sameTimes = [['id' => $first->public_id, 'startsAt' => self::iso($first->starts_at), 'areas' => $in], ['id' => $second->public_id, 'startsAt' => self::iso($second->starts_at), 'areas' => $in]];
        $toCome = [['id' => $first->public_id, 'startsAt' => self::iso($first->starts_at), 'areas' => $in], ['id' => $second->public_id, 'startsAt' => self::iso($second->starts_at->addDay()), 'areas' => $in]];

        $alone = $this->ask($event, ['type' => 'move', 'meetings' => $sameTimes, 'reason' => 'The room is too small.'], $as)->assertStatus(201)
            ->assertJsonPath('state', 'pending')->assertJsonPath('automatic', false);
        $this->callOperationFromRead('DELETE', '/api/v1/eventChangeRequests/'.$alone->json('id'), headers: $as)->assertStatus(200)->assertJsonPath('state', 'withdrawn');
        $this->ask($event, ['type' => 'move', 'meetings' => $toCome, 'reason' => 'The room is too small.'], $as)->assertStatus(201)
            ->assertJsonPath('state', 'pending')->assertJsonPath('automatic', false);

        $stored = $this->stored(Event::class)->whereKey($event->id)->sole();
        $this->assertSame($areaBefore, $this->firstAreaKey($stored), 'The class is where it was until an admin decides.');
        $this->assertTrue($this->meetings($event)[1]->starts_at->equalTo($second->starts_at));
    }

    public function test_a_move_made_at_once_applies_every_meeting_whole_with_its_areas_and_parts(): void
    {
        [$event, $teacher] = $this->taughtClass(10, signedUp: false);
        $meeting = $this->meetings($event)[0];
        $classroom = $this->ground->area('Classroom '.$this->unknownId()->value);
        $shop = $this->ground->area('Shop '.$this->unknownId()->value);
        $start = $meeting->starts_at->addDays(2);
        $hour = $start->addHour();

        $response = $this->ask($event, ['type' => 'move', 'reason' => 'Two rooms suit it.', 'meetings' => [['id' => $meeting->public_id, 'startsAt' => self::iso($start), 'areas' => [
            ['areaId' => $classroom->id, 'startsAt' => self::iso($start), 'endsAt' => self::iso($hour)],
            ['areaId' => $shop->id],
        ]]]], $this->signedIn(person: $teacher)[1])->assertStatus(201)->assertJsonPath('automatic', true);

        $response->assertJsonPath('move.meetings.0.areas.0.area.id', $classroom->id)->assertJsonPath('move.meetings.0.areas.0.endsAt', self::iso($hour))
            ->assertJsonPath('move.meetings.0.areas.1.area.id', $shop->id)->assertJsonPath('move.meetings.0.areas.1.startsAt', null);
        $rows = $this->stored(EventMeetingArea::class)->where('event_meeting_id', $meeting->id)->orderBy('position')->get()->all();
        $this->assertSame([[$classroom->key, self::iso($start), self::iso($hour)], [$shop->key, null, null]], array_map(static fn (EventMeetingArea $row): array => [$row->area_id, $row->starts_at === null ? null : self::iso($row->starts_at), $row->ends_at === null ? null : self::iso($row->ends_at)], $rows), 'Applied as asked.');
    }

    public function test_a_double_booking_names_a_draft_or_a_private_event_only_to_a_person_who_may_read_every_event(): void
    {
        [$event, $teacher] = $this->taughtClass(10, signedUp: false);
        $meeting = $this->meetings($event)[0];
        $area = $this->ground->area();
        $start = $meeting->starts_at->addDays(3)->toDateTimeImmutable();
        $this->events->event('Board meeting about a member', [$this->category], EventFixture::area($area), $start, publish: false);
        $body = $this->moveBody($event, 3, $area->id);

        $hidden = (string) $this->ask($event, $body, $this->signedIn(person: $teacher)[1])->assertStatus(409)->assertJsonPath('error.code', 'areaClash')->json('error.message');
        $this->assertStringContainsString(' is held then by another event, from ', $hidden);
        $this->assertStringNotContainsString('Board meeting', $hidden);

        [$admin, $asAdmin] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $this->teach($event, [$teacher, $admin]);
        $this->assertStringContainsString('Board meeting about a member', (string) $this->ask($event, $body, $asAdmin)->assertStatus(409)->json('error.message'));
    }

    public function test_an_instructor_outside_the_audience_of_the_class_is_told_what_concerns_teaching_it(): void
    {
        [$event, $teacher] = $this->taughtClass(5, signedUp: false);
        [, $as] = $this->signedIn(person: $teacher);

        $read = $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('whole', true)->assertJsonPath('yours.mayMoveOrCancel', true)->assertJsonPath('yours.mayRegister', false);
        $this->assertNotNull($read->json('yours.missing'), 'Registering is refused as for anyone outside the audience.');
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $this->signedIn(person: $this->people->withSignIn())[1])->assertStatus(200)
            ->assertJsonPath('whole', false)->assertJsonMissingPath('yours');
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

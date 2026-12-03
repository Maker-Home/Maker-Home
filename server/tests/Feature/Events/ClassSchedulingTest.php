<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Relationship;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Events\EventInstructor;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Courses\Courses;
use App\Services\Events\EventInstructors;
use App\Services\Permissions\PermissionFunction;
use App\Support\ActedBy;
use App\Support\EventGround\CourseFacts;
use App\Support\RateLimits\RateLimitSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;

/**
 * An instructor of a course schedules a class of it themselves (docs/design.md EVT-11, POR-12, EVT-1,
 * EVT-25, CERT-11, PRM-15, SEC-2), through `scheduleClass` and the relationship `courseInstructor`: a
 * person on the course's list makes a class of it, published at once, with themselves its one instructor,
 * that carries nothing but its meetings, its area and what its course states; a person on another course's
 * list, on none, taken off it, or whose holding was revoked or expired, is refused; it holds only with a
 * live second factor, never for a personal token or a key, and no role gives it; and the relationship
 * reaches nothing but scheduling. A double booking is warned of until the caller says to go on, and a
 * class sent twice is made once. What an instructor schedules is bounded: the course's length stands, a
 * meeting is otherwise at most twelve hours, a class has at most twelve meetings and starts at most a year
 * ahead, and a person schedules a set number of classes a day.
 */
final class ClassSchedulingTest extends ClassSchedulingTestCase
{
    public function test_an_instructor_of_the_course_schedules_a_class_published_at_once_with_themselves_its_one_instructor(): void
    {
        $course = $this->course();
        $area = $this->ground->area();
        [$teacher, $as] = $this->instructorOf($course);
        $start = $this->at(5);

        $answer = $this->schedule($course, ['meetings' => [['startsAt' => self::iso($start), 'areas' => [['areaId' => $area->id]]]]], $as)->assertStatus(201)
            ->assertJsonPath('title', $course->name)->assertJsonPath('place.area.id', $area->id)->assertJsonPath('instructors.0.id', $teacher->public_id);
        $this->assertSame('no-store', $answer->headers->get('Cache-Control'));

        $event = $this->stored(Event::class)->where('public_id', (string) $answer->json('id'))->sole();
        $this->assertNotNull($event->published_at, 'It is published with no admin\'s step between.');
        $this->assertSame([$teacher->id], $this->stored(EventInstructor::class)->where('event_id', $event->id)->pluck('person_id')->all());
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $event->id)->sole();
        $this->assertSame(self::iso($start->modify('+3 hours')), self::iso($meeting->ends_at), 'A meeting sent with its start alone ends at its course\'s length.');
        $this->assertSame([[HookName::EventPublished, ['eventId' => $event->public_id]]], array_map(static fn (array $hook): array => [$hook[0], $hook[1]], array_values(array_filter($this->eventHooks(), static fn (array $hook): bool => $hook[0] === HookName::EventPublished))));
        foreach (['event' => 'created', 'eventInstructor' => 'created'] as $record => $action) {
            $this->assertSame(1, DB::table('audit_entries')->where('record_type', $record)->where('operation_id', 'scheduleClass')->where('actor_person_id', $teacher->public_id)->where('action', $action)->count(), $record);
        }
        $publishing = DB::table('audit_entries')->where('record_type', 'event')->where('record_public_id', $event->public_id)->where('operation_id', 'scheduleClass')->where('actor_person_id', $teacher->public_id)->where('action', 'updated')->sole();
        $this->assertStringContainsString('"publishedAt"', (string) $publishing->changes, 'Publishing it is audited as the instructor\'s.');
    }

    public function test_an_instructor_schedules_a_class_in_two_areas_each_for_its_part(): void
    {
        $course = $this->course();
        $classroom = $this->ground->area('Classroom');
        $shop = $this->ground->area('Wood shop');
        [, $as] = $this->instructorOf($course);
        $start = $this->at(5);
        $hour = $start->modify('+1 hour');

        $this->schedule($course, ['meetings' => [['startsAt' => self::iso($start), 'areas' => [['areaId' => $classroom->id, 'startsAt' => self::iso($start), 'endsAt' => self::iso($hour)], ['areaId' => $shop->id, 'startsAt' => self::iso($hour), 'endsAt' => self::iso($start->modify('+3 hours'))]]]]], $as)
            ->assertStatus(201)->assertJsonPath('place.area.id', $classroom->id)
            ->assertJsonPath('meetings.0.areas.0.endsAt', self::iso($hour))->assertJsonPath('meetings.0.areas.1.area.id', $shop->id);
    }

    public function test_a_class_scheduled_is_answered_as_its_read_with_the_facts_to_who_reads_every_event_alone_and_stamps_no_role(): void
    {
        $course = $this->course();
        $body = ['meetings' => [['startsAt' => self::iso($this->at(5)), 'areas' => [['areaId' => $this->ground->area()->id]]]]];
        [$holder] = $this->instructorOf($course);
        $this->give($holder, [Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $grant = (int) $this->stored(RoleGrant::class)->where('person_id', $holder->id)->value('id');
        $asHolder = $this->live($holder);
        [, $asTeacher] = $this->instructorOf($course);

        $made = $this->schedule($course, $body, $asHolder)->assertStatus(201);
        $this->assertFalse(DB::table('role_grant_uses')->where('role_grant_id', $grant)->exists(), 'Answering the class stamps no use of the role.');
        $taught = $this->schedule($course, ['meetings' => [['startsAt' => self::iso($this->at(6)), 'areas' => [['areaId' => $this->ground->area()->id]]]]], $asTeacher)->assertStatus(201);

        $this->assertSame($this->callOperation('GET', '/api/v1/events/'.$made->json('id'), headers: $asHolder)->assertStatus(200)->json(), $made->json(), 'The holder is answered what the read answers them.');
        $made->assertJsonPath('state', 'published');
        $this->assertIsString($made->json('createdAt'));
        $this->assertArrayHasKey('access', (array) $made->json());
        $this->assertSame($this->callOperation('GET', '/api/v1/events/'.$taught->json('id'), headers: $asTeacher)->assertStatus(200)->json(), $taught->json(), 'The instructor is answered what the read answers them.');
        foreach (['state', 'private', 'onlineLink', 'createdAt', 'publishedAt', 'access', 'payArrangement', 'taxClasses', 'listings'] as $fact) {
            $taught->assertJsonMissingPath($fact);
        }
    }

    public function test_the_class_made_carries_nothing_the_body_did_not_state_but_what_its_course_states(): void
    {
        $course = $this->course();
        $area = $this->ground->area();
        [, $as] = $this->instructorOf($course);

        $id = (string) $this->schedule($course, ['meetings' => [['startsAt' => self::iso($this->at(6)), 'areas' => [['areaId' => $area->id]]]]], $as)->assertStatus(201)->json('id');

        $event = $this->stored(Event::class)->where('public_id', $id)->sole();
        $this->assertSame($course->key, $event->course_id);
        $this->assertSame($area->key, $this->firstAreaKey($event));
        foreach (['title', 'description', 'audience', 'seat_limit', 'member_price_amount', 'nonmember_price_amount', 'materials_fee_amount', 'length_seconds', 'agreements_asked', 'note', 'registration_closes_at', 'waitlist_mode', 'first_of_run_event_id'] as $column) {
            $this->assertNull($event->getAttribute($column), $column);
        }
        $this->assertFalse($event->private);
        $this->assertSame('here', $event->registration->value);
        $this->assertSame(0, $event->guest_limit);
    }

    public function test_a_person_on_another_course_s_list_or_on_none_is_refused_naming_the_permission(): void
    {
        $course = $this->course();
        $area = $this->ground->area();
        [, $onAnother] = $this->instructorOf($this->course());
        $nobody = $this->live($this->people->withSignIn());
        $before = $this->stored(Event::class)->count();

        foreach ([$onAnother, $nobody] as $as) {
            $this->schedule($course, ['meetings' => [['startsAt' => self::iso($this->at(5)), 'areas' => [['areaId' => $area->id]]]]], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsEventMineCreate->value);
        }
        $this->assertSame($before, $this->stored(Event::class)->count());
    }

    public function test_a_person_taken_off_the_list_or_whose_holding_was_revoked_or_has_expired_is_refused(): void
    {
        $course = $this->course();
        $area = $this->ground->area();
        [$takenOff, $asTakenOff] = $this->instructorOf($course);
        [$revoked, $asRevoked] = $this->instructorOf($course);
        [, $asExpired] = $this->instructorOf($course);
        [, $admin] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, Permission::CertificationsCertificationView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingRevoke, Permission::MembersPersonView]);
        $this->callOperation('DELETE', '/api/v1/courses/'.$course->id.'/instructors/'.$takenOff->public_id, headers: $admin)->assertStatus(204);
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $revoked->id)->whereNull('revoked_at')->sole();
        $this->app->make(CertificationHoldings::class)->revoke($holding, ActedBy::system(), 'Unsafe at the machine.');
        $body = ['meetings' => [['startsAt' => self::iso($this->at(20)), 'areas' => [['areaId' => $area->id]]]]];

        $this->schedule($course, $body, $asTakenOff)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsEventMineCreate->value);
        $this->schedule($course, $body, $asRevoked)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsEventMineCreate->value);

        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$this->certificationOf($course)->public_id, ['validityDays' => 10, 'renewalOpensDays' => 0], $admin)->assertStatus(200);
        $this->schedule($course, $body, $asExpired)->assertStatus(201);
        $this->travelTo(CarbonImmutable::now()->addDays(12));
        $this->schedule($course, $body, $asExpired)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsEventMineCreate->value);
        $this->travelBack();
    }

    public function test_without_a_live_second_factor_it_asks_for_one_and_names_no_role(): void
    {
        $course = $this->course();
        [$teacher] = $this->instructorOf($course);
        $notLive = $this->callers->signedIn($teacher, secondFactor: false)['headers'];

        $answer = $this->schedule($course, ['meetings' => [['startsAt' => self::iso($this->at(5)), 'areas' => [['areaId' => $this->ground->area()->id]]]]], $notLive)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertStringContainsString('schedule a class of a course you teach', (string) $answer->json('error.message'));
        $this->assertStringNotContainsStringIgnoringCase('role', (string) $answer->json('error.message'));
    }

    public function test_a_key_never_schedules_and_an_instructors_personal_token_reaches_the_course_as_they_do(): void
    {
        $course = $this->course();
        [$teacher] = $this->instructorOf($course);
        $body = ['meetings' => [['startsAt' => self::iso($this->at(5)), 'areas' => [['areaId' => $this->ground->area()->id]]]]];

        $this->assertSame(403, $this->schedule($course, $body, $this->eventsKey())->status());
        $this->assertSame($this->app->make(PermissionFunction::class)->reachedThrough($this->callers->caller($teacher), Permission::EventsEventMineCreate, $this->courseRecord($course)), $this->app->make(PermissionFunction::class)->reachedThrough($this->callers->personalTokenCaller($teacher), Permission::EventsEventMineCreate, $this->courseRecord($course)), 'A personal token is on the course\'s list as its person is.');
    }

    public function test_no_role_gives_it_so_an_admin_who_manages_events_makes_a_class_by_create_event_alone(): void
    {
        $course = $this->course();
        [, $admin] = $this->signedIn([...self::everyPermissionOf([Area::Events]), Permission::SystemGlobalAdmin]);

        $this->schedule($course, ['meetings' => [['startsAt' => self::iso($this->at(5)), 'areas' => [['areaId' => $this->ground->area()->id]]]]], $admin)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsEventMineCreate->value);
    }

    public function test_the_relationship_reaches_nothing_but_scheduling(): void
    {
        $course = $this->course();
        [$teacher, $as] = $this->instructorOf($course);
        $others = $this->events->event('Another class', [$this->ground->category()], self::elsewhere(), $this->at(9), ['courseId' => $course->id]);
        $this->onCourseList($others, [$colleague = $this->people->person()]);
        $this->assertTrue($this->app->make(EventInstructors::class)->set($others, [$colleague]));
        $answers = $this->app->make(PermissionAnswer::class);
        $caller = $this->callers->caller($teacher);

        $this->assertTrue($answers->forRecord($caller, Permission::EventsEventMineCreate, $this->courseRecord($course)));
        $this->assertSame([Relationship::CourseInstructor], $this->app->make(PermissionFunction::class)->reachedThrough($caller, Permission::EventsEventMineCreate, $this->courseRecord($course)));
        foreach ([Permission::EventsEventRosterView, Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView] as $permission) {
            $this->assertNotTrue($answers->forRecord($caller, $permission, $others), "{$permission->value} of another's class of the course");
        }
        foreach ([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView] as $permission) {
            $this->assertNotTrue($answers->forRecord($caller, $permission, $this->courseRecord($course)), "{$permission->value} of the course");
        }
        $this->callOperation('GET', '/api/v1/events/'.$others->public_id.'/registrations', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('PATCH', '/api/v1/events/'.$others->public_id, ['note' => 'Changed.'], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/events', ['courseId' => $course->id], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_double_booking_of_the_area_is_answered_until_the_caller_says_to_go_on(): void
    {
        $course = $this->course();
        $area = $this->ground->area();
        [, $as] = $this->instructorOf($course);
        $start = $this->at(7);
        $this->schedule($course, ['meetings' => [['startsAt' => self::iso($start), 'areas' => [['areaId' => $area->id]]]]], $as)->assertStatus(201);
        $before = $this->stored(Event::class)->count();
        $clashing = ['meetings' => [['startsAt' => self::iso($start->modify('+1 hour')), 'areas' => [['areaId' => $area->id]]]]];

        $this->schedule($course, $clashing, $as)->assertStatus(409)->assertJsonPath('error.code', 'areaClash')->assertJsonStructure(['error' => ['fields' => ['meetings']]]);
        $this->assertSame($before, $this->stored(Event::class)->count(), 'Nothing is saved until the caller says to go on.');
        $this->schedule($course, [...$clashing, 'allowDoubleBooking' => true], $as)->assertStatus(201);
    }

    public function test_a_double_booking_with_a_private_use_of_the_area_gives_its_times_and_not_its_title(): void
    {
        $course = $this->course();
        $area = $this->ground->area();
        [, $as] = $this->instructorOf($course);
        $start = $this->at(7);
        $this->events->event('Board meeting about a member', [$this->ground->category()], EventFixture::area($area), $start, ['private' => true], publish: false);

        $words = (string) $this->schedule($course, ['meetings' => [['startsAt' => self::iso($start->modify('+1 hour')), 'areas' => [['areaId' => $area->id]]]]], $as)->assertStatus(409)->json('error.message');

        $this->assertStringContainsString(' is held then by another event, from ', $words);
        $this->assertStringNotContainsString('Board meeting', $words);
    }

    public function test_it_is_refused_where_making_the_class_would_be_and_for_a_first_meeting_already_begun(): void
    {
        $course = $this->course();
        [, $as] = $this->instructorOf($course);
        $area = $this->ground->area();
        $before = $this->stored(Event::class)->count();

        $this->schedule($course, ['meetings' => [['startsAt' => self::iso($this->at(4)), 'areas' => [['areaId' => $area->id]]], ['startsAt' => self::iso($this->at(-1)), 'areas' => [['areaId' => $area->id]]]]], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['meetings.1.startsAt']]]);
        $this->schedule($course, ['meetings' => [['startsAt' => self::iso($this->at(4)), 'areas' => [['areaId' => $this->ground->area('Old shop', retired: true)->id]]]]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['meetings.0.areas.0.areaId']]]);
        $this->schedule($course, ['meetings' => [['startsAt' => self::iso($this->at(4)), 'areas' => [['areaId' => $area->id]]]], 'price' => 0], $as)->assertStatus(400);
        $this->app->make(Courses::class)->retire($this->courseRecord($course));
        $this->schedule($course, ['meetings' => [['startsAt' => self::iso($this->at(4)), 'areas' => [['areaId' => $area->id]]]]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['courseId']]]);
        $this->assertSame($before, $this->stored(Event::class)->count());
    }

    public function test_what_an_instructor_schedules_is_bounded_and_nothing_is_made_past_a_bound(): void
    {
        $course = $this->course();
        [, $as] = $this->instructorOf($course);
        $open = $this->course();
        DB::transaction(function () use ($open): void {
            $record = $this->courseRecord($open);
            $record->length_seconds = null;
            $record->save();
        });
        [, $asOpen] = $this->instructorOf($open);
        $area = $this->ground->area()->id;
        $start = $this->at(5);
        $before = $this->stored(Event::class)->count();

        $length = (int) $course->lengthSeconds;
        $this->assertSame(10800, $length, 'The fixture\'s course is three hours long.');
        $this->schedule($course, ['meetings' => [['startsAt' => self::iso($start), 'endsAt' => self::iso($start->modify('+60 days')), 'areas' => [['areaId' => $area]]]]], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.fields', ['meetings.0.endsAt' => "A meeting of {$course->name} is 3 hours long."]);
        $this->schedule($open, ['meetings' => [['startsAt' => self::iso($start), 'endsAt' => self::iso($start->modify('+12 hours +1 minute')), 'areas' => [['areaId' => $area]]]]], $asOpen)
            ->assertStatus(400)->assertJsonPath('error.fields', ['meetings.0.endsAt' => 'A meeting of a class you schedule is at most twelve hours long.']);
        $this->schedule($course, ['meetings' => array_map(fn (int $day): array => ['startsAt' => self::iso($this->at($day)), 'areas' => [['areaId' => $area]]], range(2, 14))], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['meetings']]]);
        $this->schedule($course, ['meetings' => [['startsAt' => self::iso($this->at(366)), 'areas' => [['areaId' => $area]]]]], $as)
            ->assertStatus(400)->assertJsonPath('error.fields', ['meetings.0.startsAt' => 'A class you schedule starts at most a year ahead.']);
        $this->assertSame($before, $this->stored(Event::class)->count(), 'Nothing is made past a bound.');

        $this->schedule($open, ['meetings' => [['startsAt' => self::iso($start), 'endsAt' => self::iso($start->modify('+12 hours')), 'areas' => [['areaId' => $area]]]], 'allowDoubleBooking' => true], $asOpen)->assertStatus(201);
        $this->schedule($course, ['meetings' => array_map(fn (int $day): array => ['startsAt' => self::iso($this->at($day)), 'areas' => [['areaId' => $area]]], range(2, 13)), 'allowDoubleBooking' => true], $as)->assertStatus(201);
        $this->schedule($course, ['meetings' => [['startsAt' => self::iso(CarbonImmutable::now()->addDays(365)), 'areas' => [['areaId' => $area]]]], 'allowDoubleBooking' => true], $as)->assertStatus(201);
        $exact = $this->at(20);
        $made = $this->schedule($course, ['meetings' => [['startsAt' => self::iso($exact), 'endsAt' => self::iso($exact->modify('+'.$length.' seconds')), 'areas' => [['areaId' => $area]]]], 'allowDoubleBooking' => true], $as)->assertStatus(201);
        $this->assertSame(self::iso($exact->modify('+'.$length.' seconds')), self::iso(new \DateTimeImmutable((string) $made->json('meetings.0.endsAt'))), 'An end that is the start and the course\'s length is taken.');
    }

    public function test_a_person_schedules_a_set_number_of_classes_a_day_and_is_then_told_how_long_to_wait(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::ClassScheduling), 2);
        $course = $this->course();
        [, $as] = $this->instructorOf($course);
        $area = $this->ground->area()->id;
        $body = fn (int $day): array => ['meetings' => [['startsAt' => self::iso($this->at($day)), 'areas' => [['areaId' => $area]]]], 'allowDoubleBooking' => true];

        $this->schedule($course, $body(5), $as)->assertStatus(201);
        $this->schedule($course, $body(6), $as)->assertStatus(201);
        $refused = $this->schedule($course, $body(7), $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertGreaterThan(3600, (int) $refused->headers->get('Retry-After'), 'The wait is what is left of the day.');
        [, $other] = $this->instructorOf($course);
        $this->schedule($course, $body(8), $other)->assertStatus(201);
    }

    public function test_only_a_class_made_counts_against_the_day_and_a_refused_call_or_a_double_booking_warned_of_costs_nothing(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::ClassScheduling), 2);
        $course = $this->course();
        [, $as] = $this->instructorOf($course);
        $area = $this->ground->area()->id;
        $start = $this->at(5);
        $this->schedule($course, ['meetings' => [['startsAt' => self::iso($start), 'areas' => [['areaId' => $area]]]]], $as)->assertStatus(201);

        $this->schedule($course, ['meetings' => [['startsAt' => self::iso($this->at(-1)), 'areas' => [['areaId' => $area]]]]], $as)->assertStatus(400);
        $this->schedule($course, ['meetings' => []], $as)->assertStatus(400);
        $clashing = ['meetings' => [['startsAt' => self::iso($start->modify('+1 hour')), 'areas' => [['areaId' => $area]]]]];
        $this->schedule($course, $clashing, $as)->assertStatus(409)->assertJsonPath('error.code', 'areaClash');
        $this->schedule($course, [...$clashing, 'allowDoubleBooking' => true], $as)->assertStatus(201);

        $this->schedule($course, ['meetings' => [['startsAt' => self::iso($this->at(9)), 'areas' => [['areaId' => $area]]]]], $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }

    public function test_a_class_sent_twice_is_made_once(): void
    {
        $course = $this->course();
        [, $as] = $this->instructorOf($course);
        $headers = [...$as, 'Idempotency-Key' => 'class-'.$this->unknownId()->value];
        $body = ['meetings' => [['startsAt' => self::iso($this->at(5)), 'areas' => [['areaId' => $this->ground->area()->id]]]]];
        $before = $this->stored(Event::class)->count();

        $first = (string) $this->callOperation('POST', '/api/v1/courses/'.$course->id.'/classes', $body, $headers)->assertStatus(201)->json('id');
        $this->callOperation('POST', '/api/v1/courses/'.$course->id.'/classes', $body, $headers)->assertStatus(201)->assertJsonPath('id', $first);

        $this->assertSame($before + 1, $this->stored(Event::class)->count());
    }

    /**
     * The certification a course's teachers hold.
     *
     * @param  CourseFacts  $course  The course.
     */
    private function certificationOf(CourseFacts $course): Certification
    {
        return $this->stored(Certification::class)->whereKey($this->courseRecord($course)->instructor_certification_id)->firstOrFail();
    }

    /**
     * The header of an integration key that manages events.
     *
     * @return array<string, string>
     */
    private function eventsKey(): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit]);
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => [Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit->value],
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }
}

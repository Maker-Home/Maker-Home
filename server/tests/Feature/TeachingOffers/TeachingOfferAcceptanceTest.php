<?php

declare(strict_types=1);

namespace Tests\Feature\TeachingOffers;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventState;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Events\EventInstructors;
use App\Services\TeachingOffers\InstructorOfTeachingOffer;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;

/**
 * Accepting an offer to teach (docs/design.md EVT-18, EVT-25, W-51 step 4): an admin who manages events
 * accepts an offer for a course, and a draft class of it is made at the start chosen with the instructor
 * on it, a double booking of its area refused until it is allowed; or an offer for a class, and the
 * instructor is put on the class. The instructor is told. An offer accepted twice makes one class; a
 * caller without the permission is refused; an instructor taken off the course's list after offering is
 * refused, and nothing is made.
 */
final class TeachingOfferAcceptanceTest extends TeachingOffersTestCase
{
    public function test_accepting_an_offer_for_a_course_makes_a_draft_class_with_the_instructor_once_and_tells_them(): void
    {
        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        $starts = $this->starts();
        $id = (string) $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $starts], $as)->assertStatus(201)->json('id');
        [, $asAdmin] = $this->eventsAdmin();
        $before = $this->stored(Event::class)->where('course_id', $course->id)->count();

        $accepted = $this->accept($id, ['startsAt' => $starts[1], 'endsAt' => substr($starts[1], 0, 11).'21:00:00Z'], $asAdmin, 'accept-once-'.$id)->assertStatus(200);
        $again = $this->accept($id, ['startsAt' => $starts[1], 'endsAt' => substr($starts[1], 0, 11).'21:00:00Z'], $asAdmin, 'accept-once-'.$id)->assertStatus(200);

        $this->assertAnswersAsDeclared($accepted);
        $accepted->assertJsonPath('status', 'accepted');
        $this->assertSame($accepted->json('event.id'), $again->json('event.id'));
        $this->assertSame($before + 1, $this->stored(Event::class)->where('course_id', $course->id)->count(), 'One class is made.');
        $class = $this->eventOf((string) $accepted->json('event.id'));
        $this->assertSame(EventState::Draft, $class->state());
        $this->assertSame([$teacher->id], array_map(static fn (Person $person): int => $person->id, $this->app->make(EventInstructors::class)->of([$class])[$class->id]));
        $this->assertCount(1, $this->hooksWith(HookName::TeachingOfferAccepted, 'teachingOfferId', $id));
        $targets = $this->app->make(InstructorOfTeachingOffer::class)->targets($this->notice('teachingOffer.accepted'), $this->hook(HookName::TeachingOfferAccepted, ['teachingOfferId' => $id]));
        $this->assertCount(1, $targets);
        $this->assertSame($teacher->id, $targets[0]->recipient->person?->id);
        $this->assertSame($course->name, $targets[0]->parameters['course']);
        $this->accept($id, ['startsAt' => $starts[0]], $asAdmin)->assertStatus(409)->assertJsonPath('error.code', 'offerEnded');
    }

    public function test_a_double_booking_of_the_area_is_refused_until_it_is_allowed_and_an_offer_for_a_course_needs_a_start(): void
    {
        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        $id = (string) $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $this->starts()], $as)->assertStatus(201)->json('id');
        [, $asAdmin] = $this->eventsAdmin();
        $area = $this->ground->area('Area '.$this->unknownId()->value);
        $taken = $this->events->event('Class', [$this->category], EventFixture::area($area), new \DateTimeImmutable($this->starts()[0]), ['courseId' => $this->demandCourse()->public_id], minutes: 180);
        $this->assertInstanceOf(Event::class, $taken);

        $this->accept($id, [], $asAdmin)->assertStatus(400)->assertJsonPath('error.fields.startsAt', 'Choose when the class starts.');
        $this->accept($id, ['startsAt' => $this->starts()[0], 'endsAt' => $this->starts()[0]], $asAdmin)->assertStatus(400);
        $clash = $this->accept($id, ['startsAt' => $this->starts()[0], 'endsAt' => substr($this->starts()[0], 0, 11).'20:00:00Z', 'areaId' => $area->id], $asAdmin)->assertStatus(409)->assertJsonPath('error.code', 'areaClash');
        $this->assertSame('open', $this->callOperation('GET', '/api/v1/teachingOffers?courseId='.$course->public_id, headers: $asAdmin)->json('items.0.status'), (string) $clash->json('error.message'));

        $this->accept($id, ['startsAt' => $this->starts()[0], 'endsAt' => substr($this->starts()[0], 0, 11).'20:00:00Z', 'areaId' => $area->id, 'allowDoubleBooking' => true], $asAdmin)->assertStatus(200)->assertJsonPath('status', 'accepted');
    }

    public function test_accepting_an_offer_for_a_class_puts_the_instructor_on_it_and_takes_no_start(): void
    {
        $course = $this->demandCourse();
        [$teacher, $as] = $this->teacherOf($course);
        $class = $this->classIn($course, 48);
        $id = (string) $this->offer($teacher, ['eventId' => $class->public_id], $as)->assertStatus(201)->json('id');
        [, $asAdmin] = $this->eventsAdmin();

        $this->accept($id, ['startsAt' => $this->starts()[0]], $asAdmin)->assertStatus(400)->assertJsonPath('error.fields.startsAt', 'An offer for a class is accepted as it is.');
        $this->accept($id, [], $asAdmin)->assertStatus(200)->assertJsonPath('status', 'accepted')->assertJsonPath('event.id', $class->public_id);

        $this->assertSame([$teacher->id], array_map(static fn (Person $person): int => $person->id, $this->app->make(EventInstructors::class)->of([$class])[$class->id]));
    }

    public function test_an_instructor_taken_off_the_course_s_list_after_offering_is_refused_and_nothing_is_made(): void
    {
        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        $id = (string) $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $this->starts()], $as)->assertStatus(201)->json('id');
        [, $asAdmin] = $this->eventsAdmin();
        $before = $this->stored(Event::class)->count();
        $this->revokeInstructor($course->id, $teacher->id);

        $this->accept($id, ['startsAt' => $this->starts()[0]], $asAdmin)->assertStatus(422)->assertJsonPath('error.code', 'notCourseInstructor');

        $this->assertSame($before, $this->stored(Event::class)->count(), 'The class made is undone with the refusal.');
        $this->assertNull($this->offerRecord($id)->ended_as);
    }

    public function test_a_caller_who_does_not_manage_events_is_refused_and_the_instructor_may_not_accept_their_own(): void
    {
        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        $id = (string) $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $this->starts()], $as)->assertStatus(201)->json('id');
        [, $asReader] = $this->signedIn([Permission::EventsTeachingOfferView, Permission::MembersPersonView]);

        $this->accept($id, ['startsAt' => $this->starts()[0]], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->accept($id, ['startsAt' => $this->starts()[0]], $asReader)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertNull($this->offerRecord($id)->ended_as);
    }

    public function test_deciding_is_for_a_person_so_a_key_that_holds_everything_else_accepts_and_declines_nothing(): void
    {
        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        $id = (string) $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $this->starts()], $as)->assertStatus(201)->json('id');
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyManage, Permission::ReportsPersonalDataExport, Permission::EventsEventManage, Permission::EventsTeachingOfferManage, Permission::EventsTeachingOfferView, Permission::MembersPersonView]);
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->unknownId()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => [Permission::EventsEventManage->value, Permission::EventsTeachingOfferManage->value, Permission::EventsTeachingOfferView->value, Permission::MembersPersonView->value],
        ], $admin)->assertStatus(201);
        $key = (string) $key->json('key');
        $asKey = ['MH-Integration-Key' => $key];

        $this->accept($id, ['startsAt' => $this->starts()[0]], $asKey)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('DELETE', '/api/v1/teachingOffers/'.$id.'?reason='.rawurlencode('Not this term.'), headers: $asKey)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertNull($this->offerRecord($id)->ended_as);
        $this->assertSame([], $this->hooksWith(HookName::TeachingOfferAccepted, 'teachingOfferId', $id));
        $this->assertSame([], $this->hooksWith(HookName::TeachingOfferDeclined, 'teachingOfferId', $id));
        $this->assertTrue(Permission::EventsTeachingOfferDecide->personOnly(), 'No key may hold it.');
    }

    public function test_an_admin_with_the_events_role_s_edit_level_neither_declines_nor_accepts_and_a_decided_offer_names_who_decided(): void
    {
        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        $id = (string) $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $this->starts()], $as)->assertStatus(201)->json('id');
        [, $asEditor] = $this->signedIn([Permission::EventsTeachingOfferManage, Permission::EventsTeachingOfferView, Permission::MembersPersonView]);
        [$admin, $asAdmin] = $this->eventsAdmin();

        $this->callOperation('DELETE', '/api/v1/teachingOffers/'.$id.'?reason='.rawurlencode('Not this term.'), headers: $asEditor)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->accept($id, ['startsAt' => $this->starts()[0]], $asEditor)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->offerRecord($id)->ended_as);

        $this->accept($id, ['startsAt' => $this->starts()[0]], $asAdmin)->assertStatus(200)->assertJsonPath('status', 'accepted');
        $this->assertSame($admin->id, $this->offerRecord($id)->ended_by_person_id, 'A decided offer names who decided it.');
    }
}

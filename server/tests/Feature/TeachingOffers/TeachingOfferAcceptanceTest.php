<?php

declare(strict_types=1);

namespace Tests\Feature\TeachingOffers;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventState;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventRepository;
use App\Services\TeachingOffers\InstructorOfTeachingOffer;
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

        $this->assertRespondsAsDeclared($accepted);
        $accepted->assertJsonPath('status', 'accepted');
        $this->assertSame($accepted->json('event.id'), $again->json('event.id'));
        $this->assertSame($before + 1, $this->stored(Event::class)->where('course_id', $course->id)->count(), 'One class is made.');
        $class = $this->eventOf((string) $accepted->json('event.id'));
        $this->assertSame(EventState::Draft, $class->state());
        $this->assertSame([$teacher->id], array_map(static fn (Person $person): int => $person->id, $this->app->make(EventInstructors::class)->of([$class])[$class->id]));
        $this->assertCount(1, $this->hooksWith(HookName::TeachingOfferAccepted, 'teachingOfferId', $id));
        $targets = $this->app->make(InstructorOfTeachingOffer::class)->getTargets($this->notice('teachingOffer.accepted'), $this->hook(HookName::TeachingOfferAccepted, ['teachingOfferId' => $id]));
        $this->assertCount(1, $targets);
        $this->assertSame($teacher->id, $targets[0]->recipient->person?->id);
        $this->assertSame($course->name, $targets[0]->parameters['course']);
        $this->accept($id, ['startsAt' => $starts[0]], $asAdmin)->assertStatus(409)->assertJsonPath('error.code', 'offerEnded');
    }

    public function test_an_offer_for_a_course_is_accepted_with_two_areas_each_for_its_part(): void
    {
        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        $id = (string) $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $this->starts()], $as)->assertStatus(201)->json('id');
        [, $asAdmin] = $this->eventsAdmin();
        $classroom = $this->ground->area('Classroom '.$this->unknownId()->value);
        $shop = $this->ground->area('Shop '.$this->unknownId()->value);
        $start = $this->starts()[0];
        $hour = substr($start, 0, 11).'19:00:00Z';
        $end = substr($start, 0, 11).'21:00:00Z';

        $accepted = $this->accept($id, ['startsAt' => $start, 'endsAt' => $end, 'areas' => [['areaId' => $classroom->id, 'startsAt' => $start, 'endsAt' => $hour], ['areaId' => $shop->id, 'startsAt' => $hour, 'endsAt' => $end]]], $asAdmin)->assertStatus(200);

        $class = $this->eventOf((string) $accepted->json('event.id'));
        $this->assertSame($classroom->key, $this->firstAreaKey($class), 'The first area is the class\'s place.');
        $this->callOperation('GET', '/api/v1/events/'.$class->public_id, headers: $asAdmin)->assertStatus(200)
            ->assertJsonPath('meetings.0.areas.1.area.id', $shop->id)->assertJsonPath('meetings.0.areas.1.startsAt', $hour);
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
        $clash = $this->accept($id, ['startsAt' => $this->starts()[0], 'endsAt' => substr($this->starts()[0], 0, 11).'20:00:00Z', 'areas' => [['areaId' => $area->id]]], $asAdmin)->assertStatus(409)->assertJsonPath('error.code', 'areaClash');
        $this->assertSame('open', $this->callOperation('GET', '/api/v1/teachingOffers?courseId='.$course->public_id, headers: $asAdmin)->json('items.0.status'), (string) $clash->json('error.message'));

        $this->accept($id, ['startsAt' => $this->starts()[0], 'endsAt' => substr($this->starts()[0], 0, 11).'20:00:00Z', 'areas' => [['areaId' => $area->id]], 'allowDoubleBooking' => true], $asAdmin)->assertStatus(200)->assertJsonPath('status', 'accepted');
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
        [, $asReader] = $this->signedIn([Permission::EventsTeachingOfferView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);

        $this->accept($id, ['startsAt' => $this->starts()[0]], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->accept($id, ['startsAt' => $this->starts()[0]], $asReader)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertNull($this->offerRecord($id)->ended_as);
    }

    public function test_an_offer_for_a_class_is_refused_where_its_instructor_was_taken_off_the_list_the_class_was_canceled_or_eight_teach_it(): void
    {
        [, $asAdmin] = $this->eventsAdmin();
        foreach (['notCourseInstructor' => 422, 'eventCanceled' => 409, 'invalidArgument' => 400] as $code => $status) {
            $course = $this->demandCourse();
            [$teacher, $as] = $this->teacherOf($course);
            $class = $this->classIn($course, 48);
            $id = (string) $this->offer($teacher, ['eventId' => $class->public_id], $as)->assertStatus(201)->json('id');
            $teaching = [];
            if ($code === 'notCourseInstructor') {
                $this->revokeInstructor($course->id, $teacher->id);
            } elseif ($code === 'eventCanceled') {
                $this->assertInstanceOf(Event::class, $this->app->make(EventRepository::class)->cancel($class, 'The room is closed.'));
            } else {
                for ($named = 0; $named < EventInstructors::MOST; $named++) {
                    $person = $this->people->person();
                    $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $course, $person));
                    $teaching[] = $person;
                }
                $this->assertTrue($this->app->make(EventInstructors::class)->set($class, $teaching));
            }

            $this->accept($id, [], $asAdmin)->assertStatus($status)->assertJsonPath('error.code', $code);

            $keys = static function (array $people): array {
                $found = array_map(static fn (Person $person): int => $person->id, $people);
                sort($found);

                return $found;
            };
            $this->assertSame($keys($teaching), $keys($this->app->make(EventInstructors::class)->of([$class])[$class->id]), "{$code}: nobody is added.");
            $this->assertNull($this->offerRecord($id)->ended_as, "{$code}: the offer is left open.");
        }
    }
}

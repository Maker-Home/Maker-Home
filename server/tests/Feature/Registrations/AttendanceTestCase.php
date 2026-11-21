<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Certifications\RenewalMethod;
use App\Enums\Events\EventAudience;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Certifications\Certifications;
use App\Services\Courses\CourseInstructors;
use App\Services\Events\EventInstructors;
use App\Support\Certifications\CertificationFacts;
use Database\Fixtures\EventFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The base of the tests of taking a class's attendance (docs/design.md EVT-9, EVT-10, CERT-3): a free class
 * for members of a course that grants certifications, its instructor, and people registered and confirmed.
 */
abstract class AttendanceTestCase extends RegistrationsTestCase
{
    /**
     * A free class for members, of a new course, starting some days from now, that nobody teaches: its
     * instructor is taken off once it is published.
     *
     * @param  int  $days  How many days from now its first meeting starts.
     * @param  int  $meetings  How many meetings it has, a week apart.
     * @param  ?string  $courseId  The id of its course; a new one when null.
     */
    protected function aClass(int $days = 3, int $meetings = 1, ?string $courseId = null): Event
    {
        $courseId ??= $this->ground->membersCourse($this->money(0), 10)->id;

        return $this->events->withoutInstructors($this->events->event('Safety class one', [$this->category], EventFixture::area($this->ground->area()), $this->at($days), ['courseId' => $courseId, 'audience' => EventAudience::Members], meetings: $meetings));
    }

    /**
     * The course an event is of.
     *
     * @param  Event  $event  A class.
     */
    protected function courseOf(Event $event): Course
    {
        return $this->stored(Course::class)->whereKey($event->course_id)->firstOrFail();
    }

    /**
     * A certification a course grants, or refreshes.
     *
     * @param  Course  $course  The course.
     * @param  bool  $refresher  Whether the course refreshes it, renewed by its refresher, rather than grants it.
     * @param  ?int  $validityDays  How many days a period lasts; null for none.
     */
    protected function certificationOf(Course $course, bool $refresher = false, ?int $validityDays = null): Certification
    {
        return $this->app->make(Certifications::class)->create(new CertificationFacts(
            'Sample certification '.bin2hex(random_bytes(3)),
            '',
            null,
            $validityDays,
            30,
            30,
            $refresher ? [RenewalMethod::RefresherCourse] : [],
            $refresher ? null : $course,
            $refresher ? $course : null,
            true,
        ));
    }

    /**
     * Make people teach a class, each put on its course's list of instructors first.
     *
     * @param  Event  $event  The class.
     * @param  list<Person>  $people  Who teaches it.
     */
    protected function teach(Event $event, array $people): void
    {
        $course = $event->course_id === null ? null : $this->courseOf($event);
        if ($course !== null) {
            foreach ($people as $person) {
                $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $course, $person));
            }
        }
        $this->assertTrue($this->app->make(EventInstructors::class)->set($event, $people));
    }

    /**
     * A member registered for a class, and confirmed.
     *
     * @param  Event  $event  The class.
     * @param  ?Person  $person  Who; a new member when null.
     */
    protected function registered(Event $event, ?Person $person = null): Registration
    {
        $made = $this->registrations->registered($event, $person ?? $this->member(null));
        $registration = $made->registrations[0];
        $this->assertNotNull($registration->confirmed_at);

        return $registration;
    }

    /**
     * The meetings of a class, the first first.
     *
     * @param  Event  $event  The class.
     * @return list<EventMeeting>
     */
    protected function meetings(Event $event): array
    {
        return array_values($this->stored(EventMeeting::class)->where('event_id', $event->id)->orderBy('starts_at')->get()->all());
    }

    /**
     * Check a registration in, as a caller.
     *
     * @param  Event  $event  The class.
     * @param  Registration  $registration  The registration.
     * @param  EventMeeting  $meeting  The meeting.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, mixed>  $more  More of the body.
     * @return TestResponse<Response>
     */
    protected function checkIn(Event $event, Registration $registration, EventMeeting $meeting, array $as, array $more = []): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/checkIns', ['eventRegistrationId' => $registration->public_id, 'meetingId' => $meeting->public_id, ...$more], $as);
    }

    /**
     * Hold an answer to a status, naming what was called when it differs.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @param  int  $status  The status it should have.
     * @param  string  $what  What was called.
     * @return TestResponse<Response>
     */
    protected function answered(TestResponse $response, int $status, string $what): TestResponse
    {
        $this->assertSame($status, $response->getStatusCode(), $what.': '.$response->getContent());

        return $response;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Courses\CourseCertifications;
use App\Services\Courses\Courses;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\Completions;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationDetails;
use App\Support\Events\CourseDetails;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The ground of the tests of a certification on its way (docs/design.md CERT-5): courses that grant a
 * certification and courses that require it, classes of them some days from now, a person's own
 * registration and cancel through the API, and a class's attendance taken and submitted.
 */
abstract class OnItsWayTestCase extends WaitlistTestCase
{
    /**
     * A course for everyone, with both prices the same and no materials fee, that requires a certification.
     *
     * @param  int  $price  Its prices, in minor units; 0 for free.
     * @param  ?Certification  $requires  What it requires; null for nothing.
     * @param  ?int  $seats  Its seats, where the course's twelve are changed.
     */
    protected function course(int $price = 0, ?Certification $requires = null, ?int $seats = null): CourseDetails
    {
        $details = $this->ground->twoPriceCourse($this->money($price), $this->money($price), $this->money(0));
        $course = $this->courseRecord($details);
        if ($seats !== null) {
            DB::transaction(static function () use ($course, $seats): void {
                $course->seats = $seats;
                $course->save();
            });
        }
        if ($requires !== null) {
            $this->app->make(CourseCertifications::class)->setRequired($course, [$requires]);
        }

        return $details;
    }

    /**
     * A certification a course grants.
     *
     * @param  CourseDetails  $course  The course.
     * @param  ?int  $validityDays  How many days a grant of it is current; null for always.
     */
    protected function grants(CourseDetails $course, ?int $validityDays = null): Certification
    {
        return $this->app->make(Certifications::class)->create(new CertificationDetails('Sample safety '.bin2hex(random_bytes(3)), '', null, $validityDays, $validityDays === null ? 30 : 1, 30, [], $this->courseRecord($course), null));
    }

    /**
     * Revoke a person's holding of a certification.
     *
     * @param  Person  $person  Who.
     * @param  Certification  $certification  What.
     */
    protected function revoke(Person $person, Certification $certification): void
    {
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $certification->id)->whereNull('revoked_at')->sole();
        $this->assertInstanceOf(CertificationHolding::class, $holding);
        $this->app->make(CertificationHoldings::class)->revoke($holding, ActedBy::system(), 'Sample reason.');
    }

    /**
     * A published class of a course, one meeting of two hours, starting some days from now.
     *
     * @param  CourseDetails  $course  The course.
     * @param  int  $days  How many days from now it starts.
     * @param  int  $hour  The hour it starts, in UTC.
     */
    protected function classOf(CourseDetails $course, int $days, int $hour = 16): Event
    {
        return $this->events->twoPriceClass($this->ground->area(), $this->category, $course, $this->at($days, $hour));
    }

    /**
     * Register a person for an event as they do it themselves, through the API.
     *
     * @param  Person  $person  Who.
     * @param  Event  $event  The event.
     * @param  array<string, string>  $as  Their headers.
     * @param  array<string, mixed>  $more  More of the body.
     * @return TestResponse<Response>
     */
    protected function register(Person $person, Event $event, array $as, array $more = []): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/eventRegistrations', ['eventId' => $event->public_id, ...$this->shownTotal($event, $person, $more['attendeeIds'] ?? [], $more['code'] ?? null), ...$more], [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
    }

    /**
     * Cancel a registration through the API.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, mixed>  $body  The body.
     * @return TestResponse<Response>
     */
    protected function cancel(Registration $registration, array $as, array $body = []): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/cancel', $body, [...$as, 'Idempotency-Key' => 'cancel-'.$this->unknownId()->value]);
    }

    /**
     * A person's one registration for an event, as it is stored.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  The person.
     */
    protected function registrationOf(Event $event, Person $person): Registration
    {
        $registration = $this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $person->id)->sole();
        $this->assertInstanceOf(Registration::class, $registration);

        return $registration;
    }

    /**
     * Take a class's attendance once its meeting has started: each registration given checked in and
     * marked completed, earning what its course grants; then submit it.
     *
     * @param  Event  $class  The class, of one meeting.
     * @param  list<Registration>  $completed  Who completed it.
     */
    protected function submit(Event $class, array $completed = []): void
    {
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $class->id)->sole();
        $this->assertInstanceOf(EventMeeting::class, $meeting);
        $this->travelTo(CarbonImmutable::instance($meeting->starts_at)->addMinutes(30));
        $admin = $this->people->withSignIn();
        foreach ($completed as $registration) {
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(CheckIns::class)->checkIn($class, $registration, $meeting, false, true, ActedBy::system()));
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(Completions::class)->set($registration, null, ActedBy::person($admin), true));
        }
        $this->assertInstanceOf(Event::class, $this->app->make(AttendanceSubmissions::class)->submit($class, ActedBy::person($admin)));
    }

    /**
     * The record of a course.
     *
     * @param  CourseDetails  $details  The course.
     */
    private function courseRecord(CourseDetails $details): Course
    {
        $course = $this->app->make(Courses::class)->record($details->id);
        $this->assertInstanceOf(Course::class, $course);

        return $course;
    }
}

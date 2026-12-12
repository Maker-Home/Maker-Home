<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SignIn\SignInFactor;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;
use App\Support\Events\CourseDetails;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the tests of an instructor's scheduling of a class share (docs/design.md EVT-11, CERT-11): a course,
 * a person put on its list of instructors and signed in with a second factor just proven, and the call
 * that schedules a class of it.
 */
abstract class ClassSchedulingTestCase extends EventsTestCase
{
    /**
     * A course for everyone, three hours long.
     */
    protected function course(): CourseDetails
    {
        return $this->ground->twoPriceCourse($this->money(2000), $this->money(3500), $this->money(0));
    }

    /**
     * A person put on a course's list of instructors, as the courses part adds them, signed in with a
     * second factor just proven.
     *
     * @param  CourseDetails  $course  The course.
     * @return array{0: Person, 1: array<string, string>} The person, and the header that names them.
     */
    protected function instructorOf(CourseDetails $course): array
    {
        $person = $this->people->withSignIn();
        $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $this->courseRecord($course), $person));

        return [$person, $this->live($person)];
    }

    /**
     * A person signed in with a second factor just proven.
     *
     * @param  Person  $person  The person.
     * @return array<string, string> The header that names them.
     */
    protected function live(Person $person): array
    {
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }

    /**
     * The stored record of a course.
     *
     * @param  CourseDetails  $course  The course.
     */
    protected function courseRecord(CourseDetails $course): Course
    {
        return $this->stored(Course::class)->whereKey($course->key)->firstOrFail();
    }

    /**
     * Schedule a class of a course, with a key of its own.
     *
     * @param  CourseDetails  $course  The course.
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    protected function schedule(CourseDetails $course, array $body, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/courses/'.$course->id.'/classes', $body, [...$headers, 'Idempotency-Key' => 'class-'.$this->unknownId()->value]);
    }
}

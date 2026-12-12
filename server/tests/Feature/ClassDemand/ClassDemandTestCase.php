<?php

declare(strict_types=1);

namespace Tests\Feature\ClassDemand;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Http\Requests\ClassRequests\RequestClassRequest;
use App\Http\Requests\Courses\ListCoursesRequest;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;
use Carbon\CarbonImmutable;
use Database\Fixtures\CourseFixture;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\WaitlistTestCase;

/**
 * What the tests of the demand for a course share (docs/design.md EVT-20, REP-10, EVT-17, CERT-8): a
 * course for everyone with its seats, its classes published each in an area of its own, a class filled by a member and
 * a member on its waiting list, asking for a course through the operation, an admin who reads the demand
 * for every course, a person on a course's list of instructors with a second factor live, and a course's
 * demand as the API gives it.
 */
abstract class ClassDemandTestCase extends WaitlistTestCase
{
    /** The form requests the operations called here bind, forgotten after each call. */
    private const array FORM_REQUESTS = [RequestClassRequest::class, ListCoursesRequest::class];

    /**
     * Call an operation, as the base class does, forgetting the form requests the call bound.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A course for everyone, free, with some seats.
     *
     * @param  int  $seats  Its seats.
     */
    protected function demandCourse(int $seats = 1): Course
    {
        return $this->app->make(CourseFixture::class)->withTwoPrices(0, 0, 0, $seats);
    }

    /**
     * A class of a course, published, starting some hours from now, in an area of its own, that nobody
     * teaches: its instructor is taken off once it is published.
     *
     * @param  Course  $course  The course.
     * @param  int  $hours  How many hours from now it starts.
     */
    protected function classIn(Course $course, int $hours): Event
    {
        $start = CarbonImmutable::now()->addHours($hours)->startOfMinute()->toDateTimeImmutable();

        return $this->events->withoutInstructors($this->events->event('Class', [$this->category], EventFixture::area($this->ground->area('Area '.$this->unknownId()->value)), $start, ['courseId' => $course->public_id], minutes: 60));
    }

    /**
     * A class of a one-seat course, its seat taken by a member, with as many members on its waiting list
     * as asked, through the operation.
     *
     * @param  Course  $course  The course.
     * @param  int  $hours  How many hours from now it starts.
     * @param  int  $waiting  How many join its waiting list.
     */
    protected function filledClass(Course $course, int $hours, int $waiting): Event
    {
        $event = $this->classIn($course, $hours);
        $this->registrations->registered($event, $this->member());
        $this->work();
        for ($joined = 0; $joined < $waiting; $joined++) {
            [, $as] = $this->signedIn(person: $this->member());
            $this->join($event, ['quantity' => 1], $as)->assertStatus(201);
        }

        return $event;
    }

    /**
     * A person who asks for a course through the operation, signed in as themselves.
     *
     * @param  Course  $course  The course.
     * @param  array<string, mixed>  $more  More of the body: the days and the times.
     */
    protected function asked(Course $course, array $more = []): Person
    {
        [$person, $as] = $this->signedIn();
        $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/classRequests', ['courseId' => $course->public_id, ...$more], [...$as, 'Idempotency-Key' => 'ask-'.$this->unknownId()->value])->assertStatus(201);

        return $person;
    }

    /**
     * An admin who reads every course and the demand for each, and the header that names them.
     *
     * @return array<string, string>
     */
    protected function demandAdmin(): array
    {
        return $this->signedIn([Permission::EventsCourseView, Permission::EventsDemandView])[1];
    }

    /**
     * A person on a course's list of instructors, signed in with a second factor just proven, and the
     * header that names them.
     *
     * @param  Course  $course  The course.
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function teacherOf(Course $course): array
    {
        $person = $this->people->withSignIn();
        $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $course, $person));
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);

        return [$person, $made['headers']];
    }

    /**
     * A course's demand as reading it by its id gives it to an admin who reads every one.
     *
     * @param  Course  $course  The course.
     * @param  ?array<string, string>  $as  Who calls; null for such an admin.
     * @return array<string, mixed>
     */
    protected function demandOf(Course $course, ?array $as = null): array
    {
        $demand = $this->callOperation('GET', '/api/v1/courses/'.$course->public_id, headers: $as ?? $this->demandAdmin())->assertStatus(200)->json('demand');
        $this->assertIsArray($demand);

        /** @var array<string, mixed> $demand */
        return $demand;
    }

    /**
     * How many statements some work runs.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    protected function statementsOf(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $before = $count;
        $work();

        return $count - $before;
    }
}

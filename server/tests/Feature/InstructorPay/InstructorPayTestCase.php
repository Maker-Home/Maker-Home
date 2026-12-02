<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\PayArrangements\SetCoursePayArrangementRequest;
use App\Http\Requests\PayArrangements\SetEventPayArrangementRequest;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\AttendanceTestCase;

/**
 * The base of the tests of how the instructors of a class are paid (docs/design.md INS-3): a class of a
 * course with its instructors, setting the course's and the class's arrangement, clearing the class's,
 * and reading both through the API.
 */
abstract class InstructorPayTestCase extends AttendanceTestCase
{
    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [SetCoursePayArrangementRequest::class, SetEventPayArrangementRequest::class];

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
     * A class some days from now and the people who teach it.
     *
     * @param  int  $teachers  How many teach it.
     * @return array{0: Event, 1: list<Person>}
     */
    protected function taughtClass(int $teachers = 1): array
    {
        $event = $this->aClass();
        $people = [];
        for ($index = 0; $index < $teachers; $index++) {
            $people[] = $this->people->withSignIn();
        }
        $this->teach($event, $people);

        return [$event, $this->teachingOrder($event)];
    }

    /**
     * Who teaches a class, in the class's order: by name.
     *
     * @param  Event  $event  The class.
     * @return list<Person>
     */
    protected function teachingOrder(Event $event): array
    {
        $keys = DB::table('event_instructors')->where('event_id', $event->id)->pluck('person_id')->all();

        return array_values($this->stored(Person::class)->whereKey($keys)->orderBy('display_name')->orderBy('id')->get()->all());
    }

    /**
     * An admin who sets and reads arrangements, reads every course and event and views people, so a share may name
     * any instructor, and the header that names them.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function payAdmin(): array
    {
        return $this->signedIn([Permission::MoneyPayArrangementDelete, Permission::MoneyPayArrangementEdit, Permission::MoneyInstructorEarningView, Permission::MoneyInstructorPaymentView, Permission::EventsCourseView, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::MembersPersonView]);
    }

    /**
     * Set a course's arrangement.
     *
     * @param  Course  $course  The course.
     * @param  array<string, mixed>  $body  The arrangement.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function setCourse(Course $course, array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/courses/'.$course->public_id.'/payArrangement', $body, $as);
    }

    /**
     * Set a class's arrangement.
     *
     * @param  Event  $event  The class.
     * @param  array<string, mixed>  $body  The arrangement and the shares.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function setEvent(Event $event, array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/payArrangement', $body, $as);
    }

    /**
     * Clear a class's arrangement.
     *
     * @param  Event  $event  The class.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function clearEvent(Event $event, array $as): TestResponse
    {
        return $this->callOperationFromRead('DELETE', '/api/v1/events/'.$event->public_id.'/payArrangement', headers: $as);
    }

    /**
     * Read a class as reading it gives it to the caller, the facts that manage it to one who reads every
     * event.
     *
     * @param  Event  $event  The class.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function managed(Event $event, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as);
    }

    /**
     * Read a course.
     *
     * @param  Course  $course  The course.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function course(Course $course, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/courses/'.$course->public_id, headers: $as);
    }

    /**
     * Submit a class's attendance as its instructor does, at half an hour into its meeting; the clock is put back.
     *
     * @param  Event  $event  The class.
     * @param  Person  $teacher  Its instructor.
     */
    protected function submitAttendance(Event $event, Person $teacher): void
    {
        $this->travelTo($this->meetings($event)[0]->starts_at->addMinutes(30));
        [, $as] = $this->signedIn(person: $teacher);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $as)->assertStatus(200);
        $this->travelBack();
    }

    /**
     * A set amount in the organization's currency, as the API takes it.
     *
     * @param  int  $amount  Minor units.
     * @return array{amount: int, currency: string}
     */
    protected function amount(int $amount): array
    {
        $money = $this->money($amount);

        return ['amount' => $money->amount, 'currency' => $money->currency];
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

<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\PayArrangements\SetProgramPayArrangementRequest;
use App\Http\Requests\PayArrangements\SetSessionPayArrangementRequest;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\AttendanceTestCase;

/**
 * The base of the tests of how the instructors of a class are paid (docs/design.md INS-3): a class of a
 * program with its instructors, setting the program's and the class's arrangement, clearing the class's,
 * and reading both through the API.
 */
abstract class InstructorPayTestCase extends AttendanceTestCase
{
    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [SetProgramPayArrangementRequest::class, SetSessionPayArrangementRequest::class];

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
     * @return array{0: Session, 1: list<Person>}
     */
    protected function taughtClass(int $teachers = 1): array
    {
        $session = $this->aClass();
        $people = [];
        for ($index = 0; $index < $teachers; $index++) {
            $people[] = $this->people->withSignIn();
        }
        $this->teach($session, $people);

        return [$session, $this->teachingOrder($session)];
    }

    /**
     * Who teaches a class, in the class's order: by name.
     *
     * @param  Session  $session  The class.
     * @return list<Person>
     */
    protected function teachingOrder(Session $session): array
    {
        $keys = DB::table('session_instructors')->where('session_id', $session->id)->pluck('person_id')->all();

        return array_values($this->stored(Person::class)->whereKey($keys)->orderBy('display_name')->orderBy('id')->get()->all());
    }

    /**
     * An admin who sets and reads arrangements, reads every program and session and views people, so a share may name
     * any instructor, and the header that names them.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function payAdmin(): array
    {
        return $this->signedIn([Permission::MoneyPayArrangementDelete, Permission::MoneyPayArrangementEdit, Permission::MoneyPersonEarningView, Permission::MoneyPersonPaymentView, Permission::EventsProgramView, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::MembersPersonView]);
    }

    /**
     * Set a program's arrangement.
     *
     * @param  Program  $program  The program.
     * @param  array<string, mixed>  $body  The arrangement.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function setProgram(Program $program, array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/programs/'.$program->public_id.'/payArrangement', $body, $as);
    }

    /**
     * Set a class's arrangement.
     *
     * @param  Session  $session  The class.
     * @param  array<string, mixed>  $body  The arrangement and the shares.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function setSession(Session $session, array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/sessions/'.$session->public_id.'/payArrangement', $body, $as);
    }

    /**
     * Clear a class's arrangement.
     *
     * @param  Session  $session  The class.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function clearSession(Session $session, array $as): TestResponse
    {
        return $this->callOperationFromRead('DELETE', '/api/v1/sessions/'.$session->public_id.'/payArrangement', headers: $as);
    }

    /**
     * Read a class as reading it gives it to the caller, the facts that manage it to one who reads every
     * event.
     *
     * @param  Session  $session  The class.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function managed(Session $session, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as);
    }

    /**
     * Read a program.
     *
     * @param  Program  $program  The program.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function program(Program $program, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/programs/'.$program->public_id, headers: $as);
    }

    /**
     * Submit a session's attendance as its instructor does, at half an hour into it; the clock is put back.
     *
     * @param  Session  $session  The class.
     * @param  Person  $teacher  Its instructor.
     */
    protected function submitAttendance(Session $session, Person $teacher): void
    {
        $this->travelTo($session->starts_at->addMinutes(30));
        [, $as] = $this->signedIn(person: $teacher);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $as)->assertStatus(200);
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

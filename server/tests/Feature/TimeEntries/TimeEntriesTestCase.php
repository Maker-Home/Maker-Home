<?php

declare(strict_types=1);

namespace Tests\Feature\TimeEntries;

use App\Enums\Catalogue\Permission;
use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Http\Requests\InstructorPay\CorrectTimeEntryRequest;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\SessionChangeRequests\DecideSessionChangeRequestRequest;
use App\Http\Requests\SessionChangeRequests\RequestSessionChangeRequest;
use App\Http\Requests\Sessions\ChangeSessionRequest;
use App\Http\Requests\TimeEntries\ListSessionTimeEntriesRequest;
use App\Http\Requests\TimeEntries\StartTimeEntryRequest;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\InstructorPay\PayArrangements;
use App\Support\InstructorPay\PayTerms;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\AttendanceTestCase;

/**
 * The base of the tests of time entries (INS-2, POR-12).
 *
 * It gives each test a class for members with its instructor, timed unless asked otherwise, and Start session, the
 * submission of its attendance, the correction and the list through the API.
 */
abstract class TimeEntriesTestCase extends AttendanceTestCase
{
    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [CorrectTimeEntryRequest::class, DecideSessionChangeRequestRequest::class, ListSessionTimeEntriesRequest::class, PagedListRequest::class, RequestSessionChangeRequest::class, ChangeSessionRequest::class, StartTimeEntryRequest::class];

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
     * A class some days from now and a person who teaches it.
     *
     * @param  int  $days  How many days from now it starts.
     * @param  bool  $timed  Whether it is timed, paid by the hours taught; otherwise it has no arrangement.
     * @return array{0: Session, 1: Person}
     */
    protected function taughtClass(int $days = 3, bool $timed = true): array
    {
        $session = $this->aClass(days: $days);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        if ($timed) {
            $this->timed($session);
        }

        return [$session, $teacher];
    }

    /**
     * Make a class timed: its own arrangement pays by the hours taught.
     *
     * @param  Session  $session  The class.
     */
    protected function timed(Session $session): void
    {
        $this->assertTrue($this->app->make(PayArrangements::class)->setForSession($session, new PayTerms(PayArrangementType::Hourly, $this->money(2500), hours: PaidHours::Taught), null));
    }

    /**
     * Press Start session.
     *
     * @param  Session  $session  The class.
     * @param  Person  $person  Whose entry.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?bool  $allowEarly  Whether an early start is taken; null sends no body.
     * @return TestResponse<Response>
     */
    protected function start(Session $session, Person $person, array $as, ?bool $allowEarly = null): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/timeEntries/'.$person->public_id.'/start', $allowEarly === null ? null : ['allowEarly' => $allowEarly], $as);
    }

    /**
     * Press End session.
     *
     * @param  Session  $session  The class.
     * @param  Person  $person  Whose entry.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function end(Session $session, Person $person, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/timeEntries/'.$person->public_id.'/end', headers: $as);
    }

    /**
     * Submit a session's attendance.
     *
     * @param  Session  $session  The class.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function submit(Session $session, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $as);
    }

    /**
     * Correct a person's times at a class.
     *
     * @param  Session  $session  The class.
     * @param  Person  $person  Whose entry.
     * @param  array<string, mixed>  $body  The times and the reason.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function correct(Session $session, Person $person, array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/timeEntries/'.$person->public_id.'/correct', $body, $as);
    }

    /**
     * List a class's entries.
     *
     * @param  Session  $session  The class.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $query  The query, with its `?`, or nothing.
     * @return TestResponse<Response>
     */
    protected function listed(Session $session, array $as, string $query = ''): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/timeEntries'.$query, headers: $as);
    }

    /**
     * An admin who manages money and sees sessions, and the header that names them.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function treasurer(): array
    {
        return $this->signedIn([Permission::MoneyTimeEntryCorrect, Permission::EventsTimeEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
    }

    /**
     * A moment as the API writes it.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    protected static function iso(\DateTimeInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}

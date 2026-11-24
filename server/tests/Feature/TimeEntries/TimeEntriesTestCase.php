<?php

declare(strict_types=1);

namespace Tests\Feature\TimeEntries;

use App\Enums\Catalogue\Permission;
use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Http\Requests\EventChangeRequests\DecideEventChangeRequestRequest;
use App\Http\Requests\EventChangeRequests\RequestEventChangeRequest;
use App\Http\Requests\Events\SetEventMeetingsRequest;
use App\Http\Requests\InstructorPay\CorrectTimeEntryRequest;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\TimeEntries\ListEventTimeEntriesRequest;
use App\Http\Requests\TimeEntries\StartClassRequest;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Services\InstructorPay\PayArrangements;
use App\Support\InstructorPay\PayTerms;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\AttendanceTestCase;

/**
 * The base of the tests of time entries (docs/design.md INS-2, POR-12): a class for members with its
 * instructor, timed unless asked otherwise, and Start class, the submission of its attendance, the
 * correction and the list through the API.
 */
abstract class TimeEntriesTestCase extends AttendanceTestCase
{
    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [CorrectTimeEntryRequest::class, DecideEventChangeRequestRequest::class, ListEventTimeEntriesRequest::class, PagedListRequest::class, RequestEventChangeRequest::class, SetEventMeetingsRequest::class, StartClassRequest::class];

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
     * @param  int  $meetings  How many meetings it has.
     * @param  bool  $timed  Whether it is timed, paid by the hours taught; otherwise it has no arrangement.
     * @return array{0: Event, 1: Person}
     */
    protected function taughtClass(int $days = 3, int $meetings = 1, bool $timed = true): array
    {
        $event = $this->aClass($days, $meetings);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        if ($timed) {
            $this->timed($event);
        }

        return [$event, $teacher];
    }

    /**
     * Make a class timed: its own arrangement pays by the hours taught.
     *
     * @param  Event  $event  The class.
     */
    protected function timed(Event $event): void
    {
        $this->assertTrue($this->app->make(PayArrangements::class)->setForEvent($event, new PayTerms(PayArrangementType::Hourly, $this->money(2500), hours: PaidHours::Taught), null));
    }

    /**
     * Press Start class.
     *
     * @param  EventMeeting  $meeting  The meeting.
     * @param  Person  $person  Whose entry.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?bool  $allowEarly  Whether an early start is taken; null sends no body.
     * @return TestResponse<Response>
     */
    protected function start(EventMeeting $meeting, Person $person, array $as, ?bool $allowEarly = null): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/eventMeetings/'.$meeting->public_id.'/timeEntries/'.$person->public_id.'/start', $allowEarly === null ? null : ['allowEarly' => $allowEarly], $as);
    }

    /**
     * Press End class.
     *
     * @param  EventMeeting  $meeting  The meeting.
     * @param  Person  $person  Whose entry.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function end(EventMeeting $meeting, Person $person, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/eventMeetings/'.$meeting->public_id.'/timeEntries/'.$person->public_id.'/end', headers: $as);
    }

    /**
     * Submit a class's attendance.
     *
     * @param  Event  $event  The class.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function submit(Event $event, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $as);
    }

    /**
     * Correct a person's times at a meeting.
     *
     * @param  EventMeeting  $meeting  The meeting.
     * @param  Person  $person  Whose entry.
     * @param  array<string, mixed>  $body  The times and the reason.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function correct(EventMeeting $meeting, Person $person, array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/eventMeetings/'.$meeting->public_id.'/timeEntries/'.$person->public_id.'/correct', $body, $as);
    }

    /**
     * List a class's entries.
     *
     * @param  Event  $event  The class.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $query  The query, with its `?`, or nothing.
     * @return TestResponse<Response>
     */
    protected function listed(Event $event, array $as, string $query = ''): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/timeEntries'.$query, headers: $as);
    }

    /**
     * An admin who manages money and sees events, and the header that names them.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function treasurer(): array
    {
        return $this->signedIn([Permission::MoneyTimeEntryCorrect, Permission::EventsTimeEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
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

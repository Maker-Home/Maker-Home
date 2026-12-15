<?php

declare(strict_types=1);

namespace Tests\Feature\EventChangeRequests;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\EventChangeRequests\DecideEventChangeRequestRequest;
use App\Http\Requests\EventChangeRequests\DeclineEventChangeRequestRequest;
use App\Http\Requests\EventChangeRequests\ListEventChangeRequestsRequest;
use App\Http\Requests\EventChangeRequests\RequestEventChangeRequest;
use App\Http\Requests\PagedListRequest;
use App\Jobs\EventChangeRequests\SendClassChangedByInstructorNotice;
use App\Jobs\EventChangeRequests\SendEventChangeRequestNotice;
use App\Models\Areas\Area;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\Permissions\StartingRoles;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\AttendanceTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\MailingLists\QueuedJobWithId;

/**
 * The base of the tests of requests to move or cancel a class (docs/design.md EVT-11): a class for members
 * with its instructor, and somebody signed up for it unless a test says not, asking and deciding through
 * the API, and the notices the decisions push.
 */
abstract class EventChangeRequestsTestCase extends AttendanceTestCase
{
    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [RequestEventChangeRequest::class, DecideEventChangeRequestRequest::class, DeclineEventChangeRequestRequest::class, ListEventChangeRequestsRequest::class, PagedListRequest::class];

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
     * A class some days from now and a person who teaches it, with a member registered for it, so a
     * request of its instructor's waits for an admin, unless nobody is to be signed up.
     *
     * @param  int  $days  How many days from now it starts.
     * @param  ?string  $courseId  The id of its course; a new one when null.
     * @param  bool  $signedUp  Whether a member is registered for it.
     * @return array{0: Event, 1: Person}
     */
    protected function taughtClass(int $days = 5, ?string $courseId = null, bool $signedUp = true): array
    {
        $event = $this->aClass($days, courseId: $courseId);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        if ($signedUp) {
            $this->registered($event);
        }

        return [$event, $teacher];
    }

    /**
     * An admin who runs events, and the header that names them.
     *
     * @return array<string, string>
     */
    protected function eventsAdmin(): array
    {
        return $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestApprove, Permission::EventsEventChangeRequestDecline, Permission::EventsEventChangeRequestView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::MembersPersonView, Permission::MembersPersonPhotoView])[1];
    }

    /**
     * Ask for a change to a class.
     *
     * @param  Event  $event  The class.
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function ask(Event $event, array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/changeRequests', $body, $as);
    }

    /**
     * The body of a request to move a class some days on, keeping its length: its end is left out, as an
     * instructor leaves it out where the course states how long a class is. The class is held in the area
     * given, or in its own where none is, for the whole class (EVT-25).
     *
     * @param  Event  $event  The class.
     * @param  int  $days  How many days on.
     * @param  ?string  $areaId  The area it is held in; null for the class's own, or none for a class in no area.
     * @return array<string, mixed>
     */
    protected function moveBody(Event $event, int $days = 7, ?string $areaId = null): array
    {
        $stored = (new Event)->newQuery()->whereKey($event->id)->firstOrFail();
        $own = $this->firstAreaKey($event);
        $areaId ??= $own === null ? null : (string) (new Area)->newQuery()->whereKey($own)->value('public_id');

        return [
            'type' => 'move',
            'reason' => 'I am away that week.',
            'startsAt' => self::iso($stored->starts_at->addDays($days)),
            ...($areaId === null ? [] : ['areas' => [['areaId' => $areaId]]]),
        ];
    }

    /**
     * An event as it is stored now.
     *
     * @param  Event  $event  The event.
     */
    protected function storedEvent(Event $event): Event
    {
        return (new Event)->newQuery()->whereKey($event->id)->firstOrFail();
    }

    /**
     * Approve a request.
     *
     * @param  string  $requestId  The request's id.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, mixed>  $body  The body.
     * @return TestResponse<Response>
     */
    protected function approve(string $requestId, array $as, array $body = []): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/eventChangeRequests/'.$requestId.'/approve', $body, $as);
    }

    /**
     * Decline a request.
     *
     * @param  string  $requestId  The request's id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function decline(string $requestId, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/eventChangeRequests/'.$requestId.'/decline', ['reason' => 'Another class holds the area then.'], $as);
    }

    /**
     * The notices pushed about a request, by their keys, in order.
     *
     * @param  string  $requestId  The request's public id.
     * @return list<string>
     */
    protected function noticesOf(string $requestId): array
    {
        $keys = [];
        foreach ($this->noticeJobs() as $job) {
            if ($job->requestId === $requestId) {
                $keys[] = $job->notice;
            }
        }

        return $keys;
    }

    /**
     * Run each notice of a request pushed, as a worker would, and take it off the queue.
     *
     * @param  string  $requestId  The request's public id.
     * @return int How many were run.
     */
    protected function sendNotices(string $requestId): int
    {
        $run = 0;
        foreach ($this->noticeJobs($requestId) as $job) {
            $job->setJob(new QueuedJobWithId('job-'.$this->unknownId()->value));
            $this->actors->actingAs(FakeActorContext::job('queuedJob:sendEventChangeRequestNotice'), function () use ($job): bool {
                $this->app->call([$job, 'handle']);

                return true;
            });
            $run++;
        }

        return $run;
    }

    /**
     * Run each notice to the events role of a change an instructor made themselves that was pushed, as a
     * worker would, and take it off the queue: of some requests alone, since other tests' stay queued.
     *
     * @param  list<string>  $requestIds  The public ids of the requests.
     * @return int How many were run.
     */
    protected function sendChangeNotices(array $requestIds): int
    {
        $run = 0;
        foreach (DB::table('jobs')->where('payload', 'like', '%SendClassChangedByInstructorNotice%')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendClassChangedByInstructorNotice::class]]) : null;
            if (! $job instanceof SendClassChangedByInstructorNotice || ! in_array($job->requestId, $requestIds, true)) {
                continue;
            }
            DB::table('jobs')->where('id', $row->id)->delete();
            $job->setJob(new QueuedJobWithId('job-'.$this->unknownId()->value));
            $this->actors->actingAs(FakeActorContext::job('queuedJob:sendClassChangedByInstructorNotice'), function () use ($job): bool {
                $this->app->call([$job, 'handle']);

                return true;
            });
            $run++;
        }

        return $run;
    }

    /**
     * A person with a sign-in who holds the events role.
     */
    protected function eventsRoleHolder(): Person
    {
        $person = $this->people->withSignIn();
        $role = $this->stored(Role::class)->where('starting_key', StartingRoles::keyOf(StartingRoles::EVENTS))->whereNull('retired_at')->sole();
        $this->assertInstanceOf(Role::class, $role);
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($person, $role, null, ActedBy::system()));

        return $person;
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

    /**
     * The notice jobs of requests pushed, in order.
     *
     * @param  ?string  $take  The public id of a request whose jobs are taken off the queue; null to take none.
     * @return list<SendEventChangeRequestNotice> All of them, or those of the request whose jobs are taken.
     */
    private function noticeJobs(?string $take = null): array
    {
        $jobs = [];
        foreach (DB::table('jobs')->where('payload', 'like', '%SendEventChangeRequestNotice%')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendEventChangeRequestNotice::class]]) : null;
            if (! $job instanceof SendEventChangeRequestNotice || ($take !== null && $job->requestId !== $take)) {
                continue;
            }
            if ($take !== null) {
                DB::table('jobs')->where('id', $row->id)->delete();
            }
            $jobs[] = $job;
        }

        return $jobs;
    }
}

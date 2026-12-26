<?php

declare(strict_types=1);

namespace Tests\Feature\SessionRequests;

use App\Contracts\Notifications\Notifier;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\SessionRequests\ChangeSessionRequestRequest;
use App\Http\Requests\SessionRequests\ListSessionRequestsRequest;
use App\Http\Requests\SessionRequests\RequestSessionRequest;
use App\Http\Requests\SessionRequests\WithdrawSessionRequestRequest;
use App\Jobs\SessionRequests\SendSessionRequestNotice;
use App\Models\People\Person;
use App\Models\SessionRequests\SessionRequest;
use App\Models\Sessions\Session;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Sessions\CategoryDetails;
use App\Support\Sessions\ProgramDetails;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Sessions\SessionsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\MailingLists\QueuedJobWithId;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * The base of the tests of session requests (EVT-17).
 *
 * It gives each test a program for everyone, a session of it published, asking through the operation, an admin who runs
 * events, the notices pushed, sent as a worker would, and a hook of the events part as a listener is given it.
 */
abstract class SessionRequestsTestCase extends SessionsTestCase
{
    /** The form requests of the tag, forgotten after each call. */
    private const array FORM_REQUESTS = [RequestSessionRequest::class, ChangeSessionRequestRequest::class, WithdrawSessionRequestRequest::class, ListSessionRequestsRequest::class];

    protected RecordingNotifier $notifier;

    protected CategoryDetails $category;

    /** The highest id of the queue's jobs when the test began: the jobs pushed before are other tests'. */
    private int $jobsBefore = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->jobsBefore = (int) DB::table('jobs')->max('id');
        $this->notifier = new RecordingNotifier;
        $this->swap(Notifier::class, $this->notifier);
        $this->category = $this->ground->category();
    }

    /**
     * Call an operation, as the base class does, forgetting the tag's form requests after it.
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
     * A program for everyone, offered.
     */
    protected function program(): ProgramDetails
    {
        return $this->ground->twoPriceProgram($this->money(2000), $this->money(3500), $this->money(0));
    }

    /**
     * A session of a program, some days on, published unless asked otherwise.
     *
     * @param  ProgramDetails  $program  The program.
     * @param  int  $days  How many days on it starts.
     * @param  bool  $publish  Whether it is published.
     * @param  bool  $private  Whether it is a private booking.
     * @param  ?\DateTimeImmutable  $start  When it starts, in place of the days on; null for those.
     */
    protected function classOf(ProgramDetails $program, int $days = 5, bool $publish = true, bool $private = false, ?\DateTimeImmutable $start = null): Session
    {
        return $this->sessions->event('Class', [$this->category], self::elsewhere(), $start ?? $this->at($days), ['programId' => $program->id, ...($private ? ['private' => true] : [])], publish: $publish);
    }

    /**
     * Ask through the operation, with an idempotency key of its own unless one is given.
     *
     * @param  Person  $person  Whose path it is.
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $as  Who calls.
     * @param  ?string  $key  The idempotency key; null for a new one.
     * @return TestResponse<Response>
     */
    protected function ask(Person $person, array $body, array $as, ?string $key = null): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/sessionRequests', $body, [...$as, 'Idempotency-Key' => $key ?? 'ask-'.self::idempotencyKey()]);
    }

    /**
     * An admin who runs sessions and manages every session request, and the header that names them.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function sessionsAdmin(): array
    {
        return $this->signedIn([Permission::EventsSessionRequestView, Permission::EventsSessionRequestWithdraw, Permission::EventsSessionRequestEdit, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
    }

    /**
     * A request as stored, by its id.
     *
     * @param  string  $id  Its public id.
     */
    protected function request(string $id): SessionRequest
    {
        $request = $this->stored(SessionRequest::class)->where('public_id', $id)->sole();
        $this->assertInstanceOf(SessionRequest::class, $request);

        return $request;
    }

    /**
     * A hook of the events part about a session, as a listener is given it.
     *
     * @param  HookName  $name  The hook.
     * @param  Session  $session  The session it names.
     */
    protected function sessionHook(HookName $name, Session $session): HookAnnouncement
    {
        return new HookAnnouncement($this->unknownId(), $name, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['sessionId' => $session->public_id], [], [], null, null, null);
    }

    /**
     * The hooks of a name announced so far about a request.
     *
     * @param  HookName  $name  The hook.
     * @param  string  $requestId  The request's public id.
     * @return list<array<string, string|int|bool|null>> What each was about.
     */
    protected function hooksAbout(HookName $name, string $requestId): array
    {
        $found = [];
        foreach ($this->hooks->announced as $hook) {
            if ($hook[0] === $name && ($hook[1]['sessionRequestId'] ?? null) === $requestId) {
                $found[] = $hook[1];
            }
        }

        return $found;
    }

    /**
     * Run each notice of session requests this test pushed, as a worker would, and take it off the queue.
     *
     * @return int How many were run.
     */
    protected function sendNotices(): int
    {
        $run = 0;
        foreach (DB::table('jobs')->where('id', '>', $this->jobsBefore)->where('payload', 'like', '%SendSessionRequestNotice%')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendSessionRequestNotice::class]]) : null;
            DB::table('jobs')->where('id', $row->id)->delete();
            if (! $job instanceof SendSessionRequestNotice) {
                continue;
            }
            $job->setJob(new QueuedJobWithId('job-'.$this->unknownId()->value));
            $this->actors->actingAs(FakeActorContext::job('queuedJob:sendSessionRequestNotice'), function () use ($job): bool {
                $this->app->call([$job, 'handle']);

                return true;
            });
            $run++;
        }

        return $run;
    }

    /**
     * The notices of one key handed to the notifier for a person.
     *
     * @param  string  $key  The notice's key.
     * @param  Person  $person  The person.
     * @return list<array<string, string>> The values of each.
     */
    protected function noticesTo(string $key, Person $person): array
    {
        $found = [];
        foreach ($this->notifier->sent as $sent) {
            if ($sent['key'] === $key && $sent['target']->recipient->person?->id === $person->id) {
                $found[] = $sent['target']->parameters;
            }
        }

        return $found;
    }
}

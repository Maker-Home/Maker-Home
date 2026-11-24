<?php

declare(strict_types=1);

namespace Tests\Feature\ClassRequests;

use App\Contracts\Notifications\Notifier;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\ClassRequests\ChangeClassRequestRequest;
use App\Http\Requests\ClassRequests\ListClassRequestsRequest;
use App\Http\Requests\ClassRequests\RequestClassRequest;
use App\Http\Requests\ClassRequests\WithdrawClassRequestRequest;
use App\Jobs\ClassRequests\SendClassRequestNotice;
use App\Models\ClassRequests\ClassRequest;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Support\EventGround\CourseFacts;
use App\Support\EventGround\EventCategoryFacts;
use App\Support\Hooks\HookAnnouncement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Events\EventsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\MailingLists\QueuedJobWithId;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * What the tests of class requests share (docs/design.md EVT-17): a course for everyone, a class of it
 * published, asking through the operation, an admin who runs events, the notices pushed, sent as a worker
 * would, and a hook of the events part as a listener is given it.
 */
abstract class ClassRequestsTestCase extends EventsTestCase
{
    /** The form requests of the tag, forgotten after each call. */
    private const array FORM_REQUESTS = [RequestClassRequest::class, ChangeClassRequestRequest::class, WithdrawClassRequestRequest::class, ListClassRequestsRequest::class];

    protected RecordingNotifier $notifier;

    protected EventCategoryFacts $category;

    /** The highest id of the queue's jobs when the test began: the jobs pushed before are other tests'. */
    private int $jobsBefore = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->jobsBefore = (int) DB::table('jobs')->max('id');
        $this->notifier = new RecordingNotifier;
        $this->app->instance(Notifier::class, $this->notifier);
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
     * A course for everyone, offered.
     */
    protected function course(): CourseFacts
    {
        return $this->ground->twoPriceCourse($this->money(2000), $this->money(3500), $this->money(0));
    }

    /**
     * A class of a course, some days on, published unless asked otherwise.
     *
     * @param  CourseFacts  $course  The course.
     * @param  int  $days  How many days on it starts.
     * @param  bool  $publish  Whether it is published.
     * @param  bool  $private  Whether it is a private booking.
     * @param  ?\DateTimeImmutable  $start  When it starts, in place of the days on; null for those.
     */
    protected function classOf(CourseFacts $course, int $days = 5, bool $publish = true, bool $private = false, ?\DateTimeImmutable $start = null): Event
    {
        return $this->events->event('Class', [$this->category], self::elsewhere(), $start ?? $this->at($days), ['courseId' => $course->id, ...($private ? ['private' => true] : [])], publish: $publish);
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
        return $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/classRequests', $body, [...$as, 'Idempotency-Key' => $key ?? 'ask-'.$this->unknownId()->value]);
    }

    /**
     * An admin who runs events and manages every class request, and the header that names them.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function eventsAdmin(): array
    {
        return $this->signedIn([Permission::EventsClassRequestView, Permission::EventsClassRequestDelete, Permission::EventsClassRequestEdit, Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
    }

    /**
     * A request as stored, by its id.
     *
     * @param  string  $id  Its public id.
     */
    protected function request(string $id): ClassRequest
    {
        $request = $this->stored(ClassRequest::class)->where('public_id', $id)->sole();
        $this->assertInstanceOf(ClassRequest::class, $request);

        return $request;
    }

    /**
     * A hook of the events part about an event, as a listener is given it.
     *
     * @param  HookName  $name  The hook.
     * @param  Event  $event  The event it names.
     */
    protected function eventHook(HookName $name, Event $event): HookAnnouncement
    {
        return new HookAnnouncement($this->unknownId(), $name, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['eventId' => $event->public_id], [], [], null, null, null);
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
            if ($hook[0] === $name && ($hook[1]['classRequestId'] ?? null) === $requestId) {
                $found[] = $hook[1];
            }
        }

        return $found;
    }

    /**
     * Run each notice of class requests this test pushed, as a worker would, and take it off the queue.
     *
     * @return int How many were run.
     */
    protected function sendNotices(): int
    {
        $run = 0;
        foreach (DB::table('jobs')->where('id', '>', $this->jobsBefore)->where('payload', 'like', '%SendClassRequestNotice%')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendClassRequestNotice::class]]) : null;
            DB::table('jobs')->where('id', $row->id)->delete();
            if (! $job instanceof SendClassRequestNotice) {
                continue;
            }
            $job->setJob(new QueuedJobWithId('job-'.$this->unknownId()->value));
            $this->actors->actingAs(FakeActorContext::job('queuedJob:sendClassRequestNotice'), function () use ($job): bool {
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

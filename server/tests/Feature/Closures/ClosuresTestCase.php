<?php

declare(strict_types=1);

namespace Tests\Feature\Closures;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Closures\DeclareClosureRequest;
use App\Http\Requests\Closures\LiftClosureRequest;
use App\Http\Requests\PagedListRequest;
use App\Jobs\Closures\SendClosureInstructorNotice;
use App\Listeners\Notifications\SendHookNotifications;
use App\Models\Closures\Closure;
use App\Models\Events\Event;
use App\Services\Hooks\HookOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\AttendanceTestCase;
use Tests\Support\Closures\QueuedNotificationPages;
use Tests\Support\FakeActorContext;
use Tests\Support\MailingLists\QueuedJobWithId;

/**
 * The base of the tests of closures (docs/design.md EVT-27): classes for members over the next days,
 * declaring and lifting through the API as an admin at the highest level of events with a fresh
 * reauthentication, and the notices of a closure run as the worker runs them.
 */
abstract class ClosuresTestCase extends AttendanceTestCase
{
    use QueuedNotificationPages;

    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [DeclareClosureRequest::class, LiftClosureRequest::class, PagedListRequest::class];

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
     * An admin who declares closures, and the header that names them.
     *
     * @return array<string, string>
     */
    protected function boardAdmin(): array
    {
        return $this->signedIn([Permission::EventsClosureDeclare, Permission::EventsEventManage])[1];
    }

    /**
     * The body of a closure over the next days, naming some events.
     *
     * @param  list<array{0: Event, 1: string}>  $events  Each event with what is done to it.
     * @param  int  $fromDays  How many days from now it starts.
     * @param  int  $toDays  How many days from now it ends.
     * @return array<string, mixed>
     */
    protected function closureBody(array $events = [], int $fromDays = 0, int $toDays = 20): array
    {
        return [
            'startsAt' => self::iso(CarbonImmutable::now()->addDays($fromDays)),
            'endsAt' => self::iso(CarbonImmutable::now()->addDays($toDays)),
            'reason' => 'A storm is coming.',
            'announcement' => 'The space is closed while the storm passes.',
            'events' => array_map(static fn (array $event): array => ['eventId' => $event[0]->public_id, 'action' => $event[1]], $events),
        ];
    }

    /**
     * Declare a closure.
     *
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function declareClosure(array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/closures', $body, $as);
    }

    /**
     * Lift a closure.
     *
     * @param  string  $closureId  The closure's id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function lift(string $closureId, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/closures/'.$closureId.'/reopening', ['announcement' => 'The space is open again.'], $as);
    }

    /**
     * How many hooks of one name the outbox holds about one closure.
     *
     * @param  HookName  $name  The hook.
     * @param  string  $closureId  The closure's public id.
     */
    protected function closureHooks(HookName $name, string $closureId): int
    {
        return DB::table('hook_outbox')->where('name', $name->value)->whereRaw("ids->>'closureId' = ?", [$closureId])->count();
    }

    /**
     * Run the notifications of a hook of a closure, as the notifications part's listener does in a worker,
     * and then each page of members it pushed: the hook is read from the outbox, so it carries what the
     * closures part announced.
     *
     * @param  HookName  $name  The hook.
     * @param  string  $closureId  The closure's public id.
     */
    protected function tell(HookName $name, string $closureId): void
    {
        $this->handOut($name, $closureId);
        $this->sendPages();
    }

    /**
     * Run the notifications part's listener for a hook of a closure, as a worker does, leaving the pages of
     * members it pushes on the queue.
     *
     * @param  HookName  $name  The hook.
     * @param  string  $closureId  The closure's public id.
     */
    protected function handOut(HookName $name, string $closureId): void
    {
        $row = DB::table('hook_outbox')->where('name', $name->value)->whereRaw("ids->>'closureId' = ?", [$closureId])->sole();
        $outbox = $this->app->make(HookOutbox::class);
        $found = DB::transaction(static fn (): ?array => $outbox->lockForFanOut((string) $row->public_id));
        $this->assertIsArray($found);
        $hook = $found['hook'];
        $this->actors->actingAs(FakeActorContext::job('queuedJob:hookListener'), function () use ($hook): bool {
            $this->app->make(SendHookNotifications::class)->handle($hook);

            return true;
        });
    }

    /**
     * Run each notice to instructors pushed for one closure, as a worker would, and take it off the queue.
     *
     * @param  string  $closureId  The closure's public id.
     * @return int How many were run.
     */
    protected function tellInstructors(string $closureId): int
    {
        $run = 0;
        foreach (DB::table('jobs')->where('payload', 'like', '%SendClosureInstructorNotice%')->where('payload', 'like', '%'.$closureId.'%')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendClosureInstructorNotice::class]]) : null;
            $this->assertInstanceOf(SendClosureInstructorNotice::class, $job);
            DB::table('jobs')->where('id', $row->id)->delete();
            $job->setJob(new QueuedJobWithId('job-'.$this->unknownId()->value));
            $this->actors->actingAs(FakeActorContext::job('queuedJob:sendClosureInstructorNotice'), function () use ($job): bool {
                $this->app->call([$job, 'handle']);

                return true;
            });
            $run++;
        }

        return $run;
    }

    /**
     * The people one notice was handed over for, by their row keys, each as often as it was.
     *
     * @param  string  $key  The notice's key.
     * @return list<int>
     */
    protected function toldOf(string $key): array
    {
        $people = [];
        foreach ($this->notifier->sent as $sent) {
            if ($sent['key'] === $key && $sent['target']->recipient->person !== null) {
                $people[] = $sent['target']->recipient->person->id;
            }
        }

        return $people;
    }

    /**
     * The closure an answer names.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    protected function closureOf(TestResponse $response): Closure
    {
        return $this->stored(Closure::class)->where('public_id', (string) $response->json('id'))->sole();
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

<?php

declare(strict_types=1);

namespace Tests\Feature\Closures;

use App\Contracts\Capabilities\MessageDestination;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Closures\DeclareClosureRequest;
use App\Http\Requests\Closures\LiftClosureRequest;
use App\Http\Requests\PagedListRequest;
use App\Jobs\Closures\SendClosureInstructorNotice;
use App\Models\Announcements\Announcement;
use App\Models\Broadcasts\Broadcast;
use App\Models\Closures\Closure;
use App\Models\Sessions\Session;
use App\Services\Announcements\AnnouncementRepository;
use App\Services\Broadcasts\BroadcastRepository;
use App\Services\Broadcasts\BroadcastSending;
use App\Support\Broadcasts\BroadcastSendRun;
use App\Support\Integrations\InstalledPlugin;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\AttendanceTestCase;
use Tests\Support\Closures\ConcurrentClosureDeclaration;
use Tests\Support\FakeActorContext;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\MailingLists\QueuedJobWithId;
use Tests\Support\Notifications\RecordingTransport;
use Tests\Support\Notifications\TransportOutbox;

/**
 * The base of the tests of closures (docs/design.md EVT-27, MSG-12): classes for members over the next
 * days, declaring and lifting through the API as an admin at the highest level of events who may post an
 * announcement, with a fresh reauthentication, and the notice to instructors run as the worker runs it. A
 * message transport of the test's own is placed where a test asks, and keeps what it carried in one outbox,
 * so nothing leaves the machine.
 *
 * The run's tests share one database and every home lists the newest announcements, so the announcements
 * of each closure a test declared are retired when the test ends, and the send of their broadcasts canceled
 * where it is not finished, so no other test's tick starts it.
 */
abstract class ClosuresTestCase extends AttendanceTestCase
{
    /** The organization's postal address every email of a broadcast ends with. */
    protected const string POSTAL = "12 Sample Street\nSample Town";

    /** The website's address. */
    protected const string FRONTEND = 'https://members.example.org';

    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [DeclareClosureRequest::class, LiftClosureRequest::class, PagedListRequest::class];

    protected TransportOutbox $outbox;

    /** @var list<string> The public ids of the closures this test declared. */
    private array $declared = [];

    /** @var list<list<string>> The sessions named by each closure this test declared in a process of its own. */
    private array $declaredElsewhere = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->outbox = new TransportOutbox;
        $this->swap(TransportOutbox::class, $this->outbox);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $announcements = [];
        foreach ((new Closure)->newQuery()->whereIn('public_id', array_values(array_unique($this->declared)))->get() as $closure) {
            $announcements[] = $closure->announcement_id;
            $announcements[] = $closure->reopening_announcement_id;
        }
        $titles = array_map(ConcurrentClosureDeclaration::title(...), $this->declaredElsewhere);
        $kept = (new Announcement)->newQuery()->where(static function (Builder $query) use ($announcements, $titles): void {
            $query->whereKey(array_values(array_filter($announcements, static fn (?int $key): bool => $key !== null)))->orWhereIn('title', $titles);
        })->get()->all();
        if ($kept !== []) {
            // Back to the moment the test began, so an announcement the test's travel ended is retired too and
            // is not current again at the next test's moment.
            $this->travelBack();
            $book = $this->app->make(AnnouncementRepository::class);
            $broadcasts = $this->app->make(BroadcastRepository::class);
            $this->actors->actingAs(FakeActorContext::job('test:retireAnnouncements'), static function () use ($book, $broadcasts, $kept): bool {
                foreach ($kept as $announcement) {
                    // A send left ordered or under way would go to every member at another test's tick.
                    $broadcast = $announcement->broadcast_id === null ? null : $broadcasts->findByKey($announcement->broadcast_id);
                    if ($broadcast !== null) {
                        $broadcasts->cancelSend($broadcast);
                    }
                    if ($announcement->retired_at === null) {
                        $book->retire($announcement);
                    }
                }

                return true;
            });
        }
        parent::tearDown();
    }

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
        if ($method === 'POST' && $uri === '/api/v1/closures' && is_string($response->json('id'))) {
            $this->declared[] = (string) $response->json('id');
        }

        return $response;
    }

    /**
     * An admin who declares closures and posts announcements, and the header that names them.
     *
     * @return array<string, string>
     */
    protected function boardAdmin(): array
    {
        return $this->signedIn([Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::EventsClosureView, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend])[1];
    }

    /**
     * Keep a closure declared other than through the operation, so its announcements are retired when the
     * test ends.
     *
     * @param  string  $publicId  The closure's public id.
     */
    protected function keepClosure(string $publicId): void
    {
        $this->declared[] = $publicId;
    }

    /**
     * Keep the closures declared in processes of their own, by the sessions each names, so their
     * announcements are retired when the test ends.
     *
     * @param  list<string>  $sessionIds  The public ids of the sessions one names.
     */
    protected function declaredElsewhere(array $sessionIds): void
    {
        $this->declaredElsewhere[] = $sessionIds;
    }

    /**
     * The body of a closure over the next days, naming some sessions, with an announcement shown to those
     * signed in and sent nowhere else.
     *
     * @param  list<array{0: Session, 1: string}>  $sessions  Each session with what is done to it.
     * @param  int  $fromDays  How many days from now it starts.
     * @param  int  $toDays  How many days from now it ends.
     * @param  array<string, mixed>  $announcement  What differs of its announcement.
     * @return array<string, mixed>
     */
    protected function closureBody(array $sessions = [], int $fromDays = 0, int $toDays = 20, array $announcement = []): array
    {
        return [
            'startsAt' => self::iso(CarbonImmutable::now()->addDays($fromDays)),
            'endsAt' => self::iso(CarbonImmutable::now()->addDays($toDays)),
            'reason' => 'A storm is coming.',
            'announcement' => ['title' => 'Closed for the storm', 'body' => 'The space is closed while the storm passes.', 'websiteVisibility' => 'signedIn', ...$announcement],
            'sessions' => array_map(static fn (array $session): array => ['sessionId' => $session[0]->public_id, 'action' => $session[1]], $sessions),
        ];
    }

    /**
     * The body of a lifting, with a reopening announcement shown for a week to those signed in and sent
     * nowhere else.
     *
     * @param  array<string, mixed>  $announcement  What differs of the reopening announcement.
     * @return array<string, mixed>
     */
    protected function liftBody(array $announcement = []): array
    {
        return ['announcement' => ['title' => 'Open again', 'body' => 'The space is open again.', 'endsAt' => self::iso(CarbonImmutable::now()->addDays(7)), 'websiteVisibility' => 'signedIn', ...$announcement]];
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
     * @param  array<string, mixed>  $announcement  What differs of the reopening announcement.
     * @return TestResponse<Response>
     */
    protected function lift(string $closureId, array $as, array $announcement = []): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/closures/'.$closureId.'/lift', $this->liftBody($announcement), $as);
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
     * Destination a message transport of the test's own, beside the plugins the test placed already, put it in use,
     * and set the organization's postal address an email of a broadcast ends with and the website's address its
     * link to manage subscriptions goes to.
     *
     * @param  list<string>  $abilities  What it declares it carries.
     */
    protected function placeTransport(array $abilities = ['carriesEmail', 'carriesChat', 'postsToDestinations']): InstalledPlugin
    {
        $this->settings->set(SystemSettings::ORGANIZATION_POSTAL_ADDRESS, self::POSTAL);
        $this->app->make(MarkedFrontends::class)->onFile(self::FRONTEND);
        $name = $this->folders->place([...RecordingTransport::placedWith($abilities), 'abilities' => $abilities, 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->readFolders();

        return $this->enable($name);
    }

    /**
     * Have a transport list these destinations, by their ids, each named after its id.
     *
     * @param  InstalledPlugin  $transport  The transport.
     * @param  string  ...$destinations  The ids.
     */
    protected function listing(InstalledPlugin $transport, string ...$destinations): void
    {
        $this->outbox->destinations[$transport->name()] = array_map(static fn (string $destination): MessageDestination => new MessageDestination($destination, 'Name of '.$destination, false), array_values($destinations));
    }

    /**
     * Run the pace of the sends once, as the scheduler's tick does, as the system.
     */
    protected function tick(): BroadcastSendRun
    {
        $run = $this->actors->actingAs(FakeActorContext::job('scheduledJob:broadcasts.sendDue'), fn (): mixed => $this->app->make(BroadcastSending::class)->run());
        $this->assertInstanceOf(BroadcastSendRun::class, $run);

        return $run;
    }

    /**
     * An announcement, as stored, by its public id.
     *
     * @param  string  $publicId  The id.
     */
    protected function announcement(string $publicId): Announcement
    {
        return (new Announcement)->newQuery()->where('public_id', $publicId)->firstOrFail();
    }

    /**
     * The broadcast an announcement holds, as stored.
     *
     * @param  Announcement  $announcement  The announcement.
     */
    protected function broadcastOf(Announcement $announcement): Broadcast
    {
        return (new Broadcast)->newQuery()->whereKey($announcement->broadcast_id)->firstOrFail();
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

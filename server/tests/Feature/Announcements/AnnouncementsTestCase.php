<?php

declare(strict_types=1);

namespace Tests\Feature\Announcements;

use App\Contracts\Capabilities\MessageDestination;
use App\Http\Requests\Announcements\ChangeAnnouncementRequest;
use App\Http\Requests\Announcements\ListAnnouncementsRequest;
use App\Http\Requests\Announcements\PostAnnouncementRequest;
use App\Models\Announcements\Announcement;
use App\Models\Broadcasts\Broadcast;
use App\Services\Announcements\AnnouncementRepository;
use App\Services\Announcements\PinSync;
use App\Services\Broadcasts\BroadcastRepository;
use App\Support\Announcements\PinRun;
use App\Support\Integrations\InstalledPlugin;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Broadcasts\BroadcastsTestCase;
use Tests\Support\FakeActorContext;

/**
 * The base of the announcements part's tests, on the broadcasts part's base: real callers, the real permission
 * function over real roles, the broadcasts part's own sending, and one message transport of the test's own that
 * carries email, text and posts, and lists the destinations a test names for it, so nothing leaves the machine.
 *
 * The run's tests share one database and every home lists the newest announcements, so each announcement a
 * test posts is retired when the test ends, and the send of its broadcast canceled where it is not finished, so
 * no other test's tick starts it.
 */
abstract class AnnouncementsTestCase extends BroadcastsTestCase
{
    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [PostAnnouncementRequest::class, ChangeAnnouncementRequest::class, ListAnnouncementsRequest::class];

    /** @var list<string> The public ids of the announcements this test posted. */
    private array $posted = [];

    /** Whether this test placed a transport that keeps pinned destinations. */
    private bool $keepsPins = false;

    #[\Override]
    protected function tearDown(): void
    {
        $ids = array_values(array_unique($this->posted));
        if ($ids !== []) {
            // Back to the moment the test began, so an announcement the test's travel ended is retired too and
            // is not current again at the next test's moment.
            $this->travelBack();
            $this->travelTo(CarbonImmutable::now('UTC')->setTime(12, 0));
            $book = $this->app->make(AnnouncementRepository::class);
            $broadcasts = $this->app->make(BroadcastRepository::class);
            $this->actors->actingAs(FakeActorContext::job('test:retireAnnouncements'), static function () use ($book, $broadcasts, $ids): bool {
                foreach ((new Announcement)->newQuery()->whereIn('public_id', $ids)->get() as $announcement) {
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
        if ($this->keepsPins) {
            // Each destination this test held is given back and its holding closed while its transport is placed, so
            // no other test's run finds it open.
            $this->outbox->persistentRefusal = null;
            $this->outbox->persistentWriteLost = null;
            $this->keepPins();
        }
        parent::tearDown();
    }

    /**
     * Call an operation, as the base class does, forgetting the part's form requests after it and keeping
     * the id of an announcement it posted.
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
        if ($method === 'POST' && $uri === '/api/v1/announcements' && is_string($response->json('id'))) {
            $this->posted[] = (string) $response->json('id');
        }

        return $response;
    }

    /**
     * Post an announcement through the operation, under a key of its own.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, mixed>  $body  The announcement; a title of the test's own, a body, an end ten days on and a website choice of those signed in are added where it names none.
     * @param  ?string  $key  The idempotency key; a new one when null.
     * @return TestResponse<Response>
     */
    protected function announce(array $as, array $body = [], ?string $key = null): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/announcements', [
            'title' => 'Notice '.$this->unknownId()->value,
            'body' => 'The space opens late tonight.',
            'endsAt' => $this->moment($this->now()->addDays(10)),
            'websiteVisibility' => 'signedIn',
            ...$body,
        ], [...$as, 'Idempotency-Key' => $key ?? 'announcement-'.$this->unknownId()->value]);
    }

    /**
     * The test's clock now, in UTC.
     */
    protected function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    /**
     * A moment as the operations take it.
     *
     * @param  CarbonImmutable  $moment  The moment.
     */
    protected function moment(CarbonImmutable $moment): string
    {
        return $moment->utc()->format('Y-m-d\TH:i:s.up');
    }

    /**
     * Keep an announcement made other than through the operation, so it is retired when the test ends.
     *
     * @param  Announcement  $announcement  The announcement.
     */
    protected function keep(Announcement $announcement): Announcement
    {
        $this->posted[] = $announcement->public_id;

        return $announcement;
    }

    /**
     * Have the test's transport list these destinations, by their ids, each named after its id.
     *
     * @param  string  ...$destinations  The ids.
     */
    protected function listing(string ...$destinations): void
    {
        $this->outbox->destinations[$this->transport->name()] = array_map(static fn (string $destination): MessageDestination => new MessageDestination($destination, 'Name of '.$destination, false), array_values($destinations));
    }

    /**
     * A destination at the test's transport, as the operation takes it.
     *
     * @param  string  $destination  Its id.
     * @return array{pluginId: string, destination: string}
     */
    protected function placeAt(string $destination): array
    {
        return ['pluginId' => $this->transport->id->value, 'destination' => $destination];
    }

    /**
     * Destination a message transport of the test's own that keeps pinned destinations, and put it in use.
     */
    protected function keeper(): InstalledPlugin
    {
        $this->keepsPins = true;

        return $this->placeTransport(['carriesChat', 'postsToDestinations', 'managesChatChannelDescriptions']);
    }

    /**
     * A new pinned destination of the test's own, at every transport of the test that keeps persistent
     * destinations, holding a text.
     *
     * @param  string  $text  What it holds.
     * @return string Its id.
     */
    protected function board(string $text = ''): string
    {
        $destination = 'P'.strtoupper(bin2hex(random_bytes(6)));
        $this->outbox->descriptions[$destination] = $text;

        return $destination;
    }

    /**
     * A pinned destination at a transport, as the post takes it.
     *
     * @param  InstalledPlugin  $plugin  The transport.
     * @param  string  $destination  Its id.
     * @return array{pluginId: string, destination: string}
     */
    protected function persistentAt(InstalledPlugin $plugin, string $destination): array
    {
        return ['pluginId' => $plugin->id->value, 'destination' => $destination];
    }

    /**
     * Run the job that keeps the pinned destinations once, as the scheduler's tick does, as the system.
     */
    protected function keepPins(): PinRun
    {
        $run = $this->actors->actingAs(FakeActorContext::job('scheduledJob:announcements.keepPins'), fn (): mixed => $this->app->make(PinSync::class)->run());
        $this->assertInstanceOf(PinRun::class, $run);

        return $run;
    }

    /**
     * The announcement of a public id, as stored.
     *
     * @param  string  $publicId  The id.
     */
    protected function announcement(string $publicId): Announcement
    {
        return (new Announcement)->newQuery()->where('public_id', $publicId)->firstOrFail();
    }

    /**
     * The broadcast an announcement made, as stored.
     *
     * @param  string  $publicId  The announcement's id.
     */
    protected function broadcastOf(string $publicId): Broadcast
    {
        $broadcast = (new Broadcast)->newQuery()->whereKey($this->announcement($publicId)->broadcast_id)->first();
        $this->assertInstanceOf(Broadcast::class, $broadcast);

        return $broadcast;
    }
}

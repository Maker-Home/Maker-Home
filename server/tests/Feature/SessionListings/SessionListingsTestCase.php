<?php

declare(strict_types=1);

namespace Tests\Feature\SessionListings;

use App\Contracts\Capabilities\SessionPublisherInterface;
use App\Enums\Catalogue\HookName;
use App\Enums\Integrations\PluginState;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\SessionListings\MarkSessionListingPostedRequest;
use App\Http\Requests\SessionListings\SetSessionPublisherDefaultsRequest;
use App\Jobs\SessionListings\PostSessionListing;
use App\Listeners\SessionListings\CancelListingsOfCanceledSession;
use App\Listeners\SessionListings\ChangeListingsOfChangedSession;
use App\Listeners\SessionListings\PostListingsOfPublishedSession;
use App\Models\Programs\Program;
use App\Models\SessionListings\SessionListing;
use App\Models\Sessions\Session;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Notifications\NotificationWordings;
use App\Services\Programs\Programs;
use App\Services\SessionListings\SessionListingNotices;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\TransportDestination;
use App\Support\Programs\ProgramChange;
use App\Support\Refusal;
use App\Support\Sessions\CategoryDetails;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Sessions\SessionsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\Integrations\PluginScript;
use Tests\Support\Integrations\ScriptedSessionPublisher;
use Tests\Support\Integrations\TestPluginFolders;
use Tests\Support\Notifications\RecordingTransport;
use Tests\Support\Notifications\TransportOutbox;

/**
 * The base of the session listings part's tests, on the events part's base.
 *
 * It gives each test a first-party frontend registered, a category for each session, and plugin folders of each test's
 * own, read alone, so no other test's place is a place here. A publisher is the scripted one, which keeps each call it
 * was asked and each listing it was handed in the script; a message transport is the recording one, with a destination
 * set on the three posts of a session, keeping what it carried in one outbox. The events part's hooks are recorded, and
 * a test hands them to the part's listeners and works the listings' jobs as a worker would.
 */
abstract class SessionListingsTestCase extends SessionsTestCase
{
    /** The frontend's address in these tests. */
    protected const string FRONTEND = 'https://members.example.org';

    protected TestPluginFolders $folders;

    protected PluginScript $script;

    protected TransportOutbox $outbox;

    protected CategoryDetails $category;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(MarkedFrontends::class)->onFile(self::FRONTEND);
        $this->script = new PluginScript;
        $this->swap(PluginScript::class, $this->script);
        $this->outbox = new TransportOutbox;
        $this->swap(TransportOutbox::class, $this->outbox);
        $this->folders = new TestPluginFolders;
        $this->readFolders();
        $this->category = $this->ground->category();
    }

    /**
     * Call an operation, as the base class does, forgetting this tag's form requests after it.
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
        foreach ([PagedListRequest::class, MarkSessionListingPostedRequest::class, SetSessionPublisherDefaultsRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * Mark a session's listing at a place posted, as a client that read the session first (API-26).
     *
     * @param  Session  $session  The session.
     * @param  InstalledPlugin  $publisher  The place.
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    protected function markListing(Session $session, InstalledPlugin $publisher, array $body, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/listings/'.$publisher->id->value.'/markPosted', $body, $headers);
    }

    /**
     * The listing at a place among the listings of a session an answer gives.
     *
     * @param  TestResponse<Response>  $answer  An answer of the session.
     * @param  InstalledPlugin  $publisher  The place.
     * @return array<string, mixed> The listing; empty where the session has none there.
     */
    protected function listingIn(TestResponse $answer, InstalledPlugin $publisher): array
    {
        foreach ((array) $answer->json('listings') as $listing) {
            if (is_array($listing) && is_array($listing['publisher'] ?? null) && ($listing['publisher']['id'] ?? null) === $publisher->id->value) {
                return $listing;
            }
        }

        return [];
    }

    /**
     * Place a scripted session publisher of the test's own and give it a state, as an admin would.
     *
     * @param  PluginState  $state  Its state.
     */
    protected function publisher(PluginState $state = PluginState::InUse): InstalledPlugin
    {
        $name = $this->folders->place([
            'capability' => 'sessionPublisherInterface',
            'contractVersion' => SessionPublisherInterface::VERSION,
            'class' => ScriptedSessionPublisher::class,
            'abilities' => [],
            'settings' => [],
            'leastAuthority' => 'A key that can only post events.',
            'services' => [],
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->readFolders();

        return $this->given($name, $state);
    }

    /**
     * Place a recording message transport of the test's own that posts to a destination, in use, with a
     * destination of its own set on each of the three posts of a session.
     *
     * @return array{0: InstalledPlugin, 1: string} The transport, and its destination.
     */
    protected function transport(): array
    {
        $abilities = ['carriesChat', 'postsToDestinations'];
        $name = $this->folders->place([...RecordingTransport::placedWith($abilities), 'abilities' => $abilities, 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->readFolders();
        $plugin = $this->given($name, PluginState::InUse);
        $place = 'C'.strtoupper(bin2hex(random_bytes(5)));
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach ([SessionListingNotices::POSTED, SessionListingNotices::CHANGED, SessionListingNotices::CANCELED] as $key) {
            $entry = $catalogue->find($key);
            $this->assertNotNull($entry);
            $this->assertTrue($this->app->make(NotificationWordings::class)->change($entry, [], [new TransportDestination($plugin->id, $place)]));
        }

        return [$plugin, $place];
    }

    /**
     * Give a plugin of the test's own a state, as an admin would.
     *
     * @param  string  $name  The plugin's name.
     * @param  PluginState  $state  Its state.
     */
    protected function given(string $name, PluginState $state): InstalledPlugin
    {
        $administration = $this->app->make(PluginAdministration::class);
        $plugin = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $administration->changeState($this->installed($name), $state)));
        $this->assertInstanceOf(InstalledPlugin::class, $plugin);

        return $plugin;
    }

    /**
     * A session of an event for everyone, a week from now, published.
     *
     * @param  string  $title  Its title.
     * @param  array<string, mixed>  $facts  Any other facts, as the sessions fixture takes them.
     * @param  bool  $publish  Whether it is published.
     */
    protected function event(string $title = 'Intro to soldering', array $facts = [], bool $publish = true): Session
    {
        return $this->sessions->event($title, [$this->category], self::elsewhere(), $this->at(7), ['description' => 'Learn to solder a kit.', 'prices.member' => $this->money(0), 'prices.nonmember' => $this->money(0), ...$facts], publish: $publish);
    }

    /**
     * Hand a session's hook to the part's listener, in a worker as the system.
     *
     * @param  HookName  $name  `session.published`, `session.changed` or `session.canceled`.
     * @param  Session  $session  The session.
     * @param  list<string>  $changed  The fields it says changed.
     */
    protected function announce(HookName $name, Session $session, array $changed = []): void
    {
        $listener = match ($name) {
            HookName::SessionPublished => PostListingsOfPublishedSession::class,
            HookName::SessionChanged => ChangeListingsOfChangedSession::class,
            HookName::SessionCanceled => CancelListingsOfCanceledSession::class,
            default => throw new \LogicException('The part listens to the events\' three hooks.'),
        };
        $hook = new HookAnnouncement($this->ids->next(), $name, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['sessionId' => $session->public_id], $changed, [], null, null, null);
        $this->actors->actingAs(FakeActorContext::job('queuedJob:runHookListener'), function () use ($listener, $hook): bool {
            $this->app->make($listener)->handle($hook);

            return true;
        });
    }

    /**
     * Work the listings' jobs pushed for some sessions, as a worker would, oldest first, and take them off the
     * queue. Only these sessions' jobs are taken, so another test's are left alone. A job that throws is taken
     * off and its throw passed on, as a worker records a try.
     *
     * @param  list<Session>  $sessions  The sessions, each the first of its run.
     * @return int How many were worked.
     */
    protected function work(array $sessions): int
    {
        $listings = $this->stored(SessionListing::class)->whereIn('session_id', array_map(static fn (Session $session): int => $session->first_of_run_session_id ?? $session->id, $sessions))->pluck('public_id')->all();
        $worked = 0;
        foreach (DB::table('jobs')->orderBy('id')->get(['id', 'payload']) as $row) {
            $payload = json_decode((string) $row->payload, true);
            $command = is_array($payload) && is_array($payload['data'] ?? null) && is_string($payload['data']['command'] ?? null) ? unserialize($payload['data']['command']) : null;
            if (! $command instanceof PostSessionListing || ! in_array($command->listingId, $listings, true)) {
                continue;
            }
            DB::table('jobs')->where('id', $row->id)->delete();
            $worked++;
            $this->actors->actingAs(FakeActorContext::job('queuedJob:postSessionListing'), fn (): mixed => $this->app->call([$command, 'handle']));
        }

        return $worked;
    }

    /**
     * The calls a publisher was asked, each as its action and the listing's key.
     *
     * @param  InstalledPlugin  $plugin  The publisher.
     * @return list<string>
     */
    protected function calls(InstalledPlugin $plugin): array
    {
        return $this->script->processed[$plugin->name()] ?? [];
    }

    /**
     * The calls a publisher was asked of one action.
     *
     * @param  InstalledPlugin  $plugin  The publisher.
     * @param  string  $action  `post`, `change` or `cancel`.
     */
    protected function callsOf(InstalledPlugin $plugin, string $action): int
    {
        return count(array_filter($this->calls($plugin), static fn (string $call): bool => str_starts_with($call, $action.':')));
    }

    /**
     * Change a session's program, as the programs part changes it.
     *
     * @param  Session  $session  The session.
     * @param  ProgramChange  $change  What changes.
     */
    protected function changeProgram(Session $session, ProgramChange $change): void
    {
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Programs::class)->change($this->stored(Program::class)->whereKey($session->program_id)->sole(), $change));
    }

    /**
     * The listing of a session at a place, read again.
     *
     * @param  Session  $session  The session, the first of its run.
     * @param  InstalledPlugin  $plugin  The place.
     */
    protected function listing(Session $session, InstalledPlugin $plugin): SessionListing
    {
        return $this->stored(SessionListing::class)->where('session_id', $session->id)->where('plugin_id', $plugin->recordId)->sole();
    }

    /**
     * An installed plugin of the test's own, by name.
     *
     * @param  string  $name  Its name.
     */
    protected function installed(string $name): InstalledPlugin
    {
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                return $plugin;
            }
        }
        $this->fail("No plugin {$name} is installed.");
    }

    /**
     * Read the test's own plugin folders again.
     */
    protected function readFolders(): void
    {
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
    }
}

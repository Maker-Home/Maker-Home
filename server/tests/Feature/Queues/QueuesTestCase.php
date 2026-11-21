<?php

declare(strict_types=1);

namespace Tests\Feature\Queues;

use App\Contracts\ActorContext;
use App\Contracts\HookAnnouncer;
use App\Contracts\People\Guardianships;
use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Integrations\PluginState;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\Queues\AddQueueItemNoteRequest;
use App\Http\Requests\Queues\ChangeQueueRequest;
use App\Http\Requests\Queues\ListQueueItemsRequest;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\SignIn\SignInSession;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\People\GuardianshipService;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\SignIn\SigningKeys;
use App\Support\ActedBy;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\PublicIdGenerator;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\PersonFixture;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\RecordingHookAnnouncer;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\TestPluginFolders;
use Tests\Support\Notifications\RecordingTransport;
use Tests\Support\Notifications\TransportOutbox;

/**
 * The base of the queues part's tests: every step real, end to end. People sign in through the sign-in
 * part's fixture and carry a token; the permission function is the real one over real roles, so which
 * queues a person reaches is exactly what the queue's roles say (D155). Reauthentications are given and hooks
 * are recorded. Message transports are placed as plugin folders of the test's own, found and guarded
 * by the real registry, keeping what they carry in one outbox.
 *
 * The queues' records are shared by every test of the run, so each test sets the roles of a queue it
 * reads before it reads it, and looks for its own items among those other tests left.
 */
abstract class QueuesTestCase extends ApiTestCase
{
    protected RecordingHookAnnouncer $hooks;

    protected CallerFixture $callers;

    protected PersonFixture $people;

    protected PublicIdGenerator $ids;

    protected TransportOutbox $outbox;

    protected TestPluginFolders $folders;

    /** How many addresses this run has handed out. */
    private static int $addresses = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->hooks = new RecordingHookAnnouncer($this->app->make(ConnectionInterface::class));
        $this->app->instance(HookAnnouncer::class, $this->hooks);
        // The run's first test migrates, and what that makes holds the announcer that was bound then.
        foreach ([RoleGrantService::class, SystemAdmins::class, RoleService::class, GuardianshipService::class, Guardianships::class] as $holdsAnnouncer) {
            $this->app->forgetInstance($holdsAnnouncer);
        }
        $reauthentications = new ScriptedReauthentications;
        $reauthentications->given = true;
        $this->app->instance(ReauthenticationVerifier::class, $reauthentications);
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $this->outbox = new TransportOutbox;
        $this->app->instance(TransportOutbox::class, $this->outbox);
        $this->folders = new TestPluginFolders;
        $this->readFolders();
        $this->callers = $this->app->make(CallerFixture::class);
        $this->people = $this->app->make(PersonFixture::class);
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $n = self::$addresses++;
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:25:'.dechex($n + 1).'::1']);
    }

    /**
     * Call an operation, as the base class does, each call as a request of its own: Passport keeps what
     * it found for the rest of a request, and the API layer's input step would hand the next call within
     * this application the form request it bound.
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
        Once::flush();
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([PagedListRequest::class, ListQueueItemsRequest::class, ChangeQueueRequest::class, AddQueueItemNoteRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());

        return $response;
    }

    /**
     * A person signed in with a token who has just given a second factor, holding a role of this test's
     * own: every area at none but those named.
     *
     * @param  array<string, Level>  $levels  Area value to level; every area at none when not given.
     * @return array{person: Person, role: Role, headers: array<string, string>, session: SignInSession}
     */
    protected function signedIn(array $levels = []): array
    {
        $signedIn = $this->callers->admin();
        $all = [];
        foreach (Area::cases() as $area) {
            $all[$area->value] = $levels[$area->value] ?? Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->ids->next()->value, new AreaLevels($all), []));
        $grant = $this->app->make(RoleGrantService::class)->give($signedIn['person'], $role, null, ActedBy::system());
        $this->assertInstanceOf(RoleGrant::class, $grant);

        return ['person' => $signedIn['person'], 'role' => $role, 'headers' => $signedIn['headers'], 'session' => $signedIn['session']];
    }

    /**
     * A person who may change queues: the system area at manage.
     *
     * @return array{person: Person, role: Role, headers: array<string, string>, session: SignInSession}
     */
    protected function manager(): array
    {
        return $this->signedIn([Area::System->value => Level::Manage]);
    }

    /**
     * Give a queue exactly these roles, through the operation, as a manager.
     *
     * @param  QueueKey  $queue  The queue.
     * @param  list<Role>  $roles  The roles.
     * @param  array<string, string>  $as  The manager's headers.
     */
    protected function giveQueue(QueueKey $queue, array $roles, array $as): void
    {
        $this->callOperationFromRead('PATCH', '/api/v1/queues/'.$queue->value, ['roleIds' => array_map(static fn (Role $role): string => $role->public_id, $roles)], $as)
            ->assertStatus(200);
    }

    /**
     * Every item of a queue the caller can list, page after page.
     *
     * @param  QueueKey  $queue  The queue.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $query  More of the query, such as `&taken=true`.
     * @return array<string, array<string, mixed>> Each item by its id.
     */
    protected function itemsOf(QueueKey $queue, array $as, string $query = ''): array
    {
        $items = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/queues/'.$queue->value.'/items?limit=200'.$query.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as);
            $response->assertStatus(200);
            $this->assertAnswersAsDeclared($response);
            foreach ((array) $response->json('items') as $item) {
                $item = (array) $item;
                $items[(string) $item['id']] = $item;
            }
            $cursor = $response->json('nextCursor');
        } while (is_string($cursor));

        return $items;
    }

    /**
     * A person who works the queues about people: members at edit, which shows a person's name, profile
     * and age (R106).
     *
     * @return array{person: Person, role: Role, headers: array<string, string>, session: SignInSession}
     */
    protected function worker(): array
    {
        return $this->signedIn([Area::Members->value => Level::Edit]);
    }

    /**
     * A young member with no guardian on record: an item of the guardian missing queue.
     *
     * @param  int  $age  Their age.
     */
    protected function minorWithoutGuardian(int $age = 12): Person
    {
        $minor = $this->people->person($age);
        $this->app->make(MembershipFixture::class)->inGoodStanding(null, $minor);

        return $minor;
    }

    /**
     * Add a guardian to a young person, through the people part's own service.
     *
     * @param  Person  $minor  The young person.
     */
    protected function addGuardian(Person $minor): Person
    {
        $guardian = $this->people->person(40);
        $this->assertTrue($this->app->make(Guardianships::class)->add($guardian, $minor));

        return $guardian;
    }

    /**
     * How many rows the queues' own tables hold, and how many audit entries are about them.
     *
     * @return array<string, int>
     */
    protected function ownRows(): array
    {
        $tables = ['queues', 'queue_roles', 'queue_shared_places', 'queue_item_takes', 'queue_item_notes'];
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->count();
        }
        $counts['audit'] = DB::table('audit_entries')->whereIn('record_table', $tables)->count();

        return $counts;
    }

    /**
     * Place a message transport of the test's own that posts to shared places, and put it in use.
     *
     * @param  list<string>  $abilities  What it declares it carries.
     */
    protected function transport(array $abilities = ['carriesChat', 'toSharedPlace']): InstalledPlugin
    {
        $name = $this->folders->place([
            ...RecordingTransport::placedWith($abilities),
            'abilities' => $abilities,
            'settings' => [],
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->readFolders();
        $administration = $this->app->make(PluginAdministration::class);
        $plugin = DB::transaction(fn (): mixed => $administration->changeState($this->plugin($name), PluginState::InUse));
        $this->assertInstanceOf(InstalledPlugin::class, $plugin);

        return $plugin;
    }

    /**
     * An installed plugin of the test's own, by name.
     *
     * @param  string  $name  Its name.
     */
    private function plugin(string $name): InstalledPlugin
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
    private function readFolders(): void
    {
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
    }
}

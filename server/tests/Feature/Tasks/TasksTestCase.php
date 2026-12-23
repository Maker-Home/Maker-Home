<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Contracts\ActorContext;
use App\Contracts\HookAnnouncer;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Integrations\PluginState;
use App\Enums\System\LogLevel;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\Tasks\AddTaskNoteRequest;
use App\Http\Requests\Tasks\ChangeTaskListRequest;
use App\Http\Requests\Tasks\ListTasksRequest;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\SignIn\SignInSession;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\People\GuardianshipService;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\SignIn\SigningKeys;
use App\Services\System\StoredLog;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicIdGenerator;
use App\Support\System\LogLine;
use Carbon\CarbonImmutable;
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
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\Integrations\TestPluginFolders;
use Tests\Support\Notifications\RecordingTransport;
use Tests\Support\Notifications\TransportOutbox;
use Tests\Support\Roles\GrantsPermissions;

/**
 * The base of the task lists part's tests, every step real, end to end.
 *
 * People sign in through the sign-in part's fixture and carry a token; the permission function is the real one over
 * real roles, so which task lists a person reaches is exactly what the task list's roles say (QUE-3); reauthentications
 * are given and hooks are recorded; and message transports are placed as plugin folders of the test's own, found and
 * guarded by the real registry, keeping what they carry in one outbox. The task lists' records are shared by every test
 * of the run, so each test sets the roles of a task list it reads before it reads it, and looks for its own items among
 * those other tests left.
 */
abstract class TasksTestCase extends ApiTestCase
{
    use GrantsPermissions;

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
        $this->swap(HookAnnouncer::class, $this->hooks);
        // A post carries a link only where a test registers the frontend it leads to.
        $this->app->make(MarkedFrontends::class)->noneOnFile();
        // The run's first test migrates, and what that makes holds the announcer that was bound then.
        foreach ([RoleGrantService::class, SystemAdmins::class, RoleService::class, GuardianshipService::class, GuardianshipRepository::class] as $holdsAnnouncer) {
            $this->app->forgetInstance($holdsAnnouncer);
        }
        $reauthentications = new ScriptedReauthentications;
        $reauthentications->given = true;
        $this->swap(ReauthenticationVerifier::class, $reauthentications);
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $this->outbox = new TransportOutbox;
        $this->swap(TransportOutbox::class, $this->outbox);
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
        foreach ([PagedListRequest::class, ListTasksRequest::class, ChangeTaskListRequest::class, AddTaskNoteRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());

        return $response;
    }

    /**
     * A person signed in with a token, holding a role of this test's own with exactly the permissions given.
     *
     * @param  list<Permission>  $permissions  The role's permissions; none when not given.
     * @return array{person: Person, role: Role, headers: array<string, string>, session: SignInSession}
     */
    protected function signedIn(array $permissions = []): array
    {
        $signedIn = $this->callers->admin();
        $role = $this->grantRoleWithPermissions($signedIn['person'], $permissions);

        return ['person' => $signedIn['person'], 'role' => $role, 'headers' => $signedIn['headers'], 'session' => $signedIn['session']];
    }

    /**
     * A person who may change task lists: every permission of the system area.
     *
     * @return array{person: Person, role: Role, headers: array<string, string>, session: SignInSession}
     */
    protected function manager(): array
    {
        return $this->signedIn(self::everyPermissionOf([Area::System]));
    }

    /**
     * Give a task list exactly these roles, through the operation, as a manager.
     *
     * @param  TaskListKey  $taskList  The task list.
     * @param  list<Role>  $roles  The roles.
     * @param  array<string, string>  $as  The manager's headers.
     */
    protected function giveTaskList(TaskListKey $taskList, array $roles, array $as): void
    {
        $this->callOperationFromRead('PATCH', '/api/v1/taskLists/'.$taskList->value, ['roleIds' => array_map(static fn (Role $role): string => $role->public_id, $roles)], $as)
            ->assertStatus(200);
    }

    /**
     * Every item of a task list the caller can list, page after page.
     *
     * @param  TaskListKey  $taskList  The task list.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $query  More of the query, such as `&assigneeId=none`.
     * @return array<string, array<string, mixed>> Each item by its id; on a task list that counts repeats, by the id of the record of its newest occurrence, which a test made.
     */
    protected function itemsOf(TaskListKey $taskList, array $as, string $query = ''): array
    {
        $items = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/taskLists/'.$taskList->value.'/tasks?limit=200'.$query.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as);
            $response->assertStatus(200);
            $this->assertRespondsAsDeclared($response);
            foreach ((array) $response->json('items') as $item) {
                $item = (array) $item;
                $items[(string) ($item['count'] === null ? $item['id'] : ((array) $item['record'])['id'])] = $item;
            }
            $cursor = $response->json('nextCursor');
        } while (is_string($cursor));

        return $items;
    }

    /**
     * A few letters of a test's own, which a fingerprint keeps as they are: a message with them repeats no
     * other test's, where a number or an id in it would be taken out.
     */
    protected static function words(): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyz';
        $letters = '';
        foreach (range(1, 16) as $destination) {
            $letters .= $alphabet[random_int(0, 25)];
        }

        return $letters;
    }

    /**
     * Log an error to the stored log, as the logger would, and give the id of its line.
     *
     * @param  string  $message  Its message.
     * @param  array<string, mixed>  $context  Its context, as the stored log keeps it.
     */
    protected function logError(string $message, array $context = []): string
    {
        $this->app->make(StoredLog::class)->write(new LogLine(CarbonImmutable::now()->utc()->toDateTimeImmutable(), LogLevel::Error, $message, null, null, $context));

        return (string) DB::table('log_entries')->where('message', $message)->orderByDesc('id')->value('public_id');
    }

    /**
     * A person who works the task lists about people: every permission of the members area, which shows a person's name, profile
     * and age (QUE-2).
     *
     * @return array{person: Person, role: Role, headers: array<string, string>, session: SignInSession}
     */
    protected function worker(): array
    {
        return $this->signedIn(self::everyPermissionOf([Area::Members]));
    }

    /**
     * A young member with no guardian on record: an item of the guardian missing task list.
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
        $this->assertTrue($this->app->make(GuardianshipRepository::class)->add($guardian, $minor));

        return $guardian;
    }

    /**
     * How many rows the task lists' own tables hold, and how many audit entries are about them.
     *
     * @return array<string, int>
     */
    protected function ownRows(): array
    {
        $tables = ['task_lists', 'task_list_roles', 'task_list_destinations', 'task_assignments', 'task_notes', 'task_resolutions'];
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->count();
        }
        $counts['audit'] = DB::table('audit_entries')->whereIn('record_table', $tables)->count();

        return $counts;
    }

    /**
     * Destination a message transport of the test's own that posts to destinations, and put it in use.
     *
     * @param  list<string>  $abilities  What it declares it carries.
     */
    protected function transport(array $abilities = ['carriesChat', 'postsToDestinations']): InstalledPlugin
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
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
    }
}

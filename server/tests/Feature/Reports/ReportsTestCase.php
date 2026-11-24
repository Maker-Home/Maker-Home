<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Contracts\ActorContext;
use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonRecords;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginState;
use App\Enums\Reports\ReportPeriodType;
use App\Enums\SignIn\SignInFactor;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\Reports\ChangeSavedViewRequest;
use App\Http\Requests\Reports\CreateReportScheduleRequest;
use App\Http\Requests\Reports\CreateSavedViewRequest;
use App\Http\Requests\Reports\ListSavedViewsRequest;
use App\Http\Requests\Reports\RunReportRequest;
use App\Listeners\JobQueue\ActAsQueuedJob;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\AuditPath;
use App\Services\Audit\CurrentActorContext;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\JobQueue\QueuePayloads;
use App\Services\Ledger\Ledger;
use App\Services\Memberships\MembershipService;
use App\Services\Permissions\RoleService;
use App\Services\Reports\ReportDefinitions;
use App\Support\Files\FilesSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Closure;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Plugins\LocalDisk\LocalDiskStorage;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\TestPluginFolders;
use Tests\Support\Notifications\RecordingTransport;
use Tests\Support\Notifications\TransportOutbox;
use Tests\Support\Reports\RecordingNotifier;
use Tests\Support\Reports\SampleReport;

/**
 * The base of the reports part's tests, on the memberships part's base: real callers, the real
 * permission function, every setting at its default as values a test can change. The notifier records
 * what it would send, unless a test asks for the real one over a message transport of its own. A test
 * declares reports of its own under keys of its own, and where it exports, a local disk store of its own
 * keeps the files. A test of a scheduled job runs it through the schedule's own event, as a tick does,
 * under the real actor context with nobody acting.
 */
abstract class ReportsTestCase extends MembershipsTestCase
{
    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [PagedListRequest::class, RunReportRequest::class, CreateSavedViewRequest::class, ChangeSavedViewRequest::class, CreateReportScheduleRequest::class, ListSavedViewsRequest::class];

    protected RecordingNotifier $notifier;

    /** What the test's message transports carried, once it asks for the real notifier. */
    protected TransportOutbox $outbox;

    /** The test's plugin folders, made when it first places a plugin. */
    private ?TestPluginFolders $folders = null;

    /** The real actor context, once a test asks for it; null while the base class's fake is used. */
    private ?CurrentActorContext $realActors = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->notifier = new RecordingNotifier($this->app->make(ConnectionInterface::class));
        $this->app->instance(Notifier::class, $this->notifier);
        $this->outbox = new TransportOutbox;
        $this->app->instance(TransportOutbox::class, $this->outbox);
    }

    /**
     * Send through the real notifier, over a message transport of the test's own that carries email and
     * chat to a person and posts to a shared place, from now on.
     *
     * @return InstalledPlugin The transport.
     */
    protected function realNotifier(): InstalledPlugin
    {
        $this->app->forgetInstance(Notifier::class);

        return $this->transport();
    }

    /**
     * Place a message transport of the test's own and put it in use.
     *
     * @param  list<string>  $abilities  What it declares it carries.
     */
    protected function transport(array $abilities = ['carriesEmail', 'carriesChat', 'toSharedPlace']): InstalledPlugin
    {
        $name = $this->plugins()->place([
            'class' => RecordingTransport::class,
            'abilities' => $abilities,
            'settings' => [],
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->readPlugins();
        $administration = $this->app->make(PluginAdministration::class);
        $plugin = DB::transaction(fn (): mixed => $administration->changeState($this->installed($name), PluginState::InUse));
        $this->assertInstanceOf(InstalledPlugin::class, $plugin);

        return $plugin;
    }

    /**
     * The email address a person's messages go to.
     *
     * @param  Person  $person  The person.
     */
    protected function emailOf(Person $person): string
    {
        return (string) $this->app->make(PersonRecords::class)->email($person)?->value;
    }

    /**
     * Act through the real actor context from now on, in place of the base class's fake: bound, and
     * held by everything made after, the audit path and the database connection's own services
     * included, which are made again. A person acts for the fixtures, as with the fake.
     */
    protected function useRealActors(): void
    {
        $real = new CurrentActorContext;
        $this->app->instance(ActorContext::class, $real);
        foreach ([AuditPath::class, Ledger::class, MembershipService::class, QueuePayloads::class, ActAsQueuedJob::class] as $holdsActors) {
            $this->app->forgetInstance($holdsActors);
        }
        $connection = $this->app->make(ConnectionInterface::class);
        $this->assertInstanceOf(AuditedConnection::class, $connection);
        // The connection makes its record services at first use and keeps them: they are made again.
        (function (): void {
            $this->services = null;
        })->call($connection);
        $this->actors->forget();
        $real->actAs(FakeActorContext::person());
        $this->realActors = $real;
    }

    /**
     * Run a built-in job of the reports part through the schedule's own event, as a tick does: under the
     * real actor context, with nobody acting, as the scheduler's process has nobody; a person acts for
     * the fixtures again after.
     *
     * @param  class-string  $job  The job's class, which names its event.
     */
    protected function runScheduled(string $job): void
    {
        $real = $this->realActors;
        $this->assertNotNull($real, 'A job is run under the real actor context: the test asks for it first.');
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === $job));
        $this->assertCount(1, $events);
        $real->forget();
        try {
            $events[0]->run($this->app);
        } finally {
            $this->assertNull($real->current(), 'The job puts back nobody acting when it ends.');
            $real->actAs(FakeActorContext::person());
        }
    }

    /**
     * Call an operation, as the base class does, forgetting the reports' form requests after it, and
     * putting back the person acting for the fixtures on the real actor context where the test uses it.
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
        $this->realActors?->actAs(FakeActorContext::person());

        return $response;
    }

    /**
     * Declare a report of the test's own.
     *
     * @param  Closure(ReportQuery): list<ReportRowValues>  $rows  Its rows for a query.
     * @param  Permission  $permission  The permission it needs.
     * @param  ReportPeriodType  $period  What it is run for.
     * @param  bool  $heavy  Whether it is heavy.
     * @param  bool  $personal  Whether it holds personal data.
     * @param  ?Closure(ReportQuery): array<string, list<Money>>  $moneyTotals  Its money totals for a
     *                                                                          query, which give it a
     *                                                                          money column; null for none.
     * @param  list<Permission>  $rowPermissions  The permissions its rows may ask.
     */
    protected function sample(Closure $rows, Permission $permission = Permission::MembersPersonList, ReportPeriodType $period = ReportPeriodType::Day, bool $heavy = false, bool $personal = true, ?Closure $moneyTotals = null, array $rowPermissions = []): SampleReport
    {
        $report = new SampleReport('sample'.substr($this->ids->next()->value, 0, 12), $period, $heavy, $permission, $rows, $personal, moneyTotals: $moneyTotals, rowPermissions: $rowPermissions);
        $this->app->make(ReportDefinitions::class)->add(static fn (): SampleReport => $report);

        return $report;
    }

    /**
     * A role of the test's own giving some permissions, with nobody holding it.
     *
     * @param  list<Permission>  $permissions  What it gives.
     */
    protected function role(array $permissions): Role
    {
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = Level::None;
        }
        foreach ($permissions as $permission) {
            $level = $permission->level();
            if ($level !== null && ! $levels[$permission->area()->value]->includes($level)) {
                $levels[$permission->area()->value] = $level;
            }
        }

        return $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->ids->next()->value, new AreaLevels($levels), []));
    }

    /**
     * The headers of a person signed in again, who has just given a second factor: a session's powers
     * lapse once the reauthentication is old.
     *
     * @param  Person  $person  The person.
     * @return array<string, string>
     */
    protected function signedInAgain(Person $person): array
    {
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }

    /**
     * A key made through the operation by an admin who holds what it is given and may give it.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that names it.
     */
    protected function key(array $permissions): array
    {
        $held = [];
        foreach ([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::ReportsReportRunExportPersonalData, ...$permissions] as $permission) {
            $held[$permission->value] = $permission;
        }
        [, $admin] = $this->signedIn(array_values($held));
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }

    /**
     * A local disk store of the test's own, turned on and named in the settings, to keep exports' files.
     */
    protected function storage(): void
    {
        $root = $this->plugins()->root;
        $name = 'Disk'.$this->ids->next()->value;
        mkdir($root.'/'.$name);
        $manifest = json_decode((string) file_get_contents(base_path('plugins/LocalDisk/manifest.json')), true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        file_put_contents($root.'/'.$name.'/manifest.json', json_encode([...$manifest, 'name' => $name], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->readPlugins();
        $folder = $this->folder('files');
        $administration = $this->app->make(PluginAdministration::class);
        $plugin = DB::transaction(function () use ($administration, $name, $folder): InstalledPlugin {
            $changed = $administration->changeSettings($this->installed($name), [LocalDiskStorage::FOLDER_SETTING => $folder]);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);
            $changed = $administration->changeState($this->installed($name), PluginState::InUse);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);

            return $changed;
        });
        $this->settings->set(FilesSettings::PLUGIN, $plugin->id->value);
    }

    /**
     * The test's plugin folders.
     */
    private function plugins(): TestPluginFolders
    {
        if ($this->folders === null) {
            $this->folders = new TestPluginFolders;
            $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
            // The registry may have been made already, with the application's own plugin folders.
            $this->app->forgetInstance(PluginRegistry::class);
        }

        return $this->folders;
    }

    /**
     * Read the test's own plugin folders again, as the admin's next request would, so the one just placed
     * is found.
     */
    private function readPlugins(): void
    {
        $this->plugins();
        $this->app->make(PluginFolders::class)->readAgain();
    }

    /**
     * An installed plugin, by name.
     *
     * @param  string  $name  Its name.
     */
    private function installed(string $name): InstalledPlugin
    {
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                return $plugin;
            }
        }
        $this->fail("No plugin {$name} is installed.");
    }

    /**
     * A new folder of the test's own in the run's temporary folder.
     *
     * @param  string  $stem  The start of its name.
     */
    private function folder(string $stem): string
    {
        $folder = sys_get_temp_dir().'/'.$stem.'-'.bin2hex(random_bytes(6));
        mkdir($folder, 0o700, true);

        return (string) realpath($folder);
    }
}

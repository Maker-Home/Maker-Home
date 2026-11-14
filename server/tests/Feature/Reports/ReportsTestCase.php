<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Contracts\Notifications\Notifier;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginState;
use App\Enums\Reports\ReportPeriodKind;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\Reports\ChangeSavedViewRequest;
use App\Http\Requests\Reports\CreateReportScheduleRequest;
use App\Http\Requests\Reports\CreateSavedViewRequest;
use App\Http\Requests\Reports\RunReportRequest;
use App\Services\Files\StoredFiles;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Reports\ReportDefinitions;
use App\Support\Files\FilesSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Plugins\LocalDisk\LocalDiskStorage;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\Reports\RecordingNotifier;
use Tests\Support\Reports\SampleReport;

/**
 * The base of the reports part's tests, on the memberships part's base: real callers, the real
 * permission function, every setting at its default as values a test can change. The notifier records
 * what it would send. A test declares reports of its own under keys of its own, and where it exports, a
 * local disk store of its own keeps the files.
 */
abstract class ReportsTestCase extends MembershipsTestCase
{
    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [PagedListRequest::class, RunReportRequest::class, CreateSavedViewRequest::class, ChangeSavedViewRequest::class, CreateReportScheduleRequest::class];

    protected RecordingNotifier $notifier;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->notifier = new RecordingNotifier($this->app->make(ConnectionInterface::class));
        $this->app->instance(Notifier::class, $this->notifier);
    }

    /**
     * Call an operation, as the base class does, forgetting the reports' form requests after it.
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
     * Declare a report of the test's own.
     *
     * @param  Closure(ReportQuery): list<ReportRowValues>  $rows  Its rows for a query.
     * @param  Permission  $permission  The permission it needs.
     * @param  ReportPeriodKind  $period  What it is run for.
     * @param  bool  $heavy  Whether it is heavy.
     * @param  bool  $personal  Whether it holds personal data.
     */
    protected function sample(Closure $rows, Permission $permission = Permission::MembersPersonList, ReportPeriodKind $period = ReportPeriodKind::Day, bool $heavy = false, bool $personal = true): SampleReport
    {
        $report = new SampleReport('sample'.substr($this->ids->next()->value, 0, 12), $period, $heavy, $permission, $rows, $personal);
        $this->app->make(ReportDefinitions::class)->add(static fn (): SampleReport => $report);

        return $report;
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
        foreach ([Permission::SystemIntegrationKeyManage, Permission::ReportsPersonalDataExport, ...$permissions] as $permission) {
            $held[$permission->value] = $permission;
        }
        [, $admin] = $this->signedIn(array_values($held));
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'endsAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }

    /**
     * A local disk store of the test's own, turned on and named in the settings, to keep exports' files.
     */
    protected function storage(): void
    {
        $root = $this->folder('plugins');
        $name = 'Disk'.$this->ids->next()->value;
        mkdir($root.'/'.$name);
        $manifest = json_decode((string) file_get_contents(base_path('plugins/LocalDisk/manifest.json')), true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        file_put_contents($root.'/'.$name.'/manifest.json', json_encode([...$manifest, 'name' => $name], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->app->instance(PluginFolders::class, new PluginFolders([$root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->app->forgetInstance(StoredFiles::class);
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

<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Contracts\ActorContext;
use App\Contracts\CallerIdentifier;
use App\Contracts\DatabaseHostDisk;
use App\Contracts\PermissionAnswer;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialKind;
use App\Enums\Integrations\PluginState;
use App\Services\Backups\BackupDecrypter;
use App\Services\Backups\BackupDestinations;
use App\Services\Backups\BackupKeySource;
use App\Services\Backups\BackupMaker;
use App\Services\Backups\BackupRestorer;
use App\Services\Backups\BackupWork;
use App\Services\Backups\RestoreTester;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\Caller;
use App\Support\Backups\BackupSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\SettingDeclarations;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Plugins\FolderBackup\FolderBackupDestination;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\FakeActorContext;
use Tests\Support\FakeDatabaseHostDisk;
use Tests\Support\MemoryLogger;
use Tests\Support\StaticSettings;

/**
 * The base of the backups part's tests: each test has a folder destination of its own, a copy of the
 * folder plugin under a name of its own writing to a folder of its own that holds the operator's
 * marker, turned on and named in the settings; a backup key of its own; a database host with room for a
 * scratch copy; a log in memory; and callers named by bearer token with the part's own permission fake. The run's database keeps what every earlier test made, so a test reads only what
 * its own destination holds.
 */
abstract class BackupsTestCase extends ApiTestCase
{
    protected ScriptedCallerIdentifier $callers;

    protected BackupsPermissions $permissions;

    protected PublicIdGenerator $ids;

    protected StaticSettings $settings;

    protected MemoryLogger $log;

    /** The folder the test's destination writes to. */
    protected string $folder;

    /** The test's destination plugin's name. */
    protected string $destination;

    /** The test's backup key, in the environment's form. */
    protected string $keyText;

    /** The database host's free disk, as the test sets it. */
    protected FakeDatabaseHostDisk $disk;

    /** The folder that holds the test's plugin folders. */
    protected string $pluginRoot;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $this->callers = new ScriptedCallerIdentifier;
        $this->permissions = new BackupsPermissions;
        $this->app->instance(CallerIdentifier::class, $this->callers);
        $this->app->instance(PermissionAnswer::class, $this->permissions);
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);

        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $this->settings);

        $this->disk = new FakeDatabaseHostDisk(1 << 50);
        $this->app->instance(DatabaseHostDisk::class, $this->disk);
        $this->useKey('1:'.bin2hex(random_bytes(32)));
        $this->pluginRoot = $this->newFolder('plugins');
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->pluginRoot], $this->log));
        $this->folder = $this->newFolder('backups');
        touch($this->folder.'/'.FolderBackupDestination::MARKER);
        $this->destination = $this->placeDestination($this->folder);
        $this->settings->set(BackupSettings::DESTINATION, $this->destination);
    }

    /**
     * Use a backup key from now on, in the environment's form.
     *
     * @param  string  $text  The key.
     * @param  ?string  $previous  The retired keys, comma-separated.
     */
    protected function useKey(string $text, ?string $previous = null): void
    {
        $this->keyText = $text;
        $this->app->instance(BackupKeySource::class, new BackupKeySource($text, $previous));
        $this->forgetBackupServices();
    }

    /**
     * Install a copy of the folder plugin under a name of its own, writing to a folder, and turn it on
     * as an admin would.
     *
     * @param  string  $folder  Its folder setting.
     * @return string The plugin's name.
     */
    protected function placeDestination(string $folder): string
    {
        $name = 'Folder'.$this->ids->next()->value;
        mkdir($this->pluginRoot.'/'.$name);
        $manifest = json_decode((string) file_get_contents(base_path('plugins/FolderBackup/manifest.json')), true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        $manifest['name'] = $name;
        file_put_contents($this->pluginRoot.'/'.$name.'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->app->forgetInstance(PluginFolders::class);
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->pluginRoot], $this->log));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->forgetBackupServices();

        $administration = $this->app->make(PluginAdministration::class);
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): InstalledPlugin => DB::transaction(function () use ($administration, $name, $folder): InstalledPlugin {
            $changed = $administration->changeSettings($this->plugin($name), [FolderBackupDestination::FOLDER_SETTING => $folder]);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);
            $changed = $administration->changeState($this->plugin($name), PluginState::InUse);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);

            return $changed;
        }));

        return $name;
    }

    /**
     * Move the clock past every run any test has recorded, so the runs this test makes are the newest
     * and their times are its own.
     */
    protected function travelPastEveryRun(): void
    {
        $latest = DB::table('backup_runs')->max('finished_at');
        if (is_string($latest)) {
            $this->travelTo(CarbonImmutable::parse($latest)->addHour());
        }
    }

    /**
     * The files the test's destination folder holds, by name, but for the marker.
     *
     * @return list<string>
     */
    protected function folderFiles(): array
    {
        return array_values(array_diff(scandir($this->folder) ?: [], ['.', '..', FolderBackupDestination::MARKER]));
    }

    /**
     * Every file in the run's temporary folder that backup work makes there.
     *
     * @return list<string>
     */
    protected function temporaryBackupFiles(): array
    {
        return glob(sys_get_temp_dir().'/'.BackupWork::TEMPORARY_PREFIX.'*') ?: [];
    }

    /**
     * The scratch database of this run's restore tests, when it exists now.
     *
     * @return list<string>
     */
    protected function scratchDatabases(): array
    {
        $name = RestoreTester::scratchNameFor(DB::connection()->getDatabaseName());

        return array_values(array_map(static fn (object $row): string => (string) ((array) $row)['datname'], DB::select('SELECT datname FROM pg_database WHERE datname = ?', [$name])));
    }

    /**
     * A person signed in with a token of the given scope, holding some permissions.
     *
     * @param  list<Permission>  $permissions  What they hold.
     * @param  TokenScope  $scope  The token's scope.
     * @return array{0: PublicId, 1: array<string, string>} The person, and the header that names them.
     */
    protected function person(array $permissions = [], TokenScope $scope = TokenScope::Everything): array
    {
        $personId = $this->ids->next();
        $credential = $scope === TokenScope::PersonalToken ? CredentialKind::PersonalToken : CredentialKind::Token;
        $this->callers->accept($personId->value, new Caller($credential, $personId, $this->ids->next(), [$scope]));
        foreach ($permissions as $permission) {
            $this->permissions->hold($personId, $permission);
        }

        return [$personId, ['Authorization' => 'Bearer '.$personId->value]];
    }

    /**
     * A new folder of the run's own, outside the application's folders.
     *
     * @param  string  $stem  Its name's stem.
     */
    protected function newFolder(string $stem): string
    {
        $folder = sys_get_temp_dir().'/'.$stem.'-'.bin2hex(random_bytes(6));
        mkdir($folder, 0o700, true);

        return (string) realpath($folder);
    }

    /**
     * An installed plugin, by name.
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
     * Forget the part's services, so the next one made takes what the test has just changed.
     */
    private function forgetBackupServices(): void
    {
        foreach ([
            BackupDestinations::class,
            BackupMaker::class,
            RestoreTester::class,
            BackupRestorer::class,
            BackupDecrypter::class,
        ] as $service) {
            $this->app->forgetInstance($service);
        }
    }
}

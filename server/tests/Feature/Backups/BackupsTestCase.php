<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Contracts\ActorContext;
use App\Contracts\Authorizer;
use App\Contracts\CallerIdentifier;
use App\Contracts\DatabaseHostDisk;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\Integrations\PluginState;
use App\Services\Audit\MigrationWindow;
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
use App\Support\Backups\CheckoutVersion;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\SettingDeclarations;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\DB;
use Plugins\FolderBackup\FolderBackupDestination;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\FakeActorContext;
use Tests\Support\FakeDatabaseHostDisk;
use Tests\Support\MemoryLogger;
use Tests\Support\StaticSettings;
use Tests\TestRun;

/**
 * The base of the backups part's tests: each test has a folder destination, a backup key and a database host of
 * its own, a log in memory, and callers named by bearer token with the part's own permission fake.
 *
 * The tests run on a database of the part's own, copied from a template migrated once in the run, and not on the
 * run's: a backup holds every stored file its database records, and the run's database records the files of every
 * other test class, some of whose bytes are gone on purpose, so no backup made on it could be whole. The classes
 * that keep no file share one, dropped as the run ends; a class whose tests keep files says so ({@see
 * databaseForEachTest()}) and has one for each test, dropped after it. The database's name has the run's prefix
 * and is locked for as long as it lives, so a run killed before it is dropped leaves it to the next run's reaper.
 */
abstract class BackupsTestCase extends ApiTestCase
{
    /** @var array<string, string> The database of each test class, by the class, while it lives. */
    private static array $databases = [];

    /** @var array<string, \PDO> The connection that holds each class's database's lock, by the class. */
    private static array $databaseLocks = [];

    /** The migrated database every class's own is copied from, once made; null before. */
    private static ?string $template = null;

    /** @var array<string, list<string>> The other databases each class made, by the class, to drop with its own. */
    private static array $otherDatabases = [];

    /** The test's retired backup keys, in the environment's form. */
    private ?string $previousKeys = null;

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

    /** The version of the code the test's backups carry: none, unless the test gives a checkout. */
    protected CheckoutVersion $code;

    /**
     * Boot the application on the class's own database, once it has one: every connection made to the
     * run's database, the stored log's and the cache's own beside the default, is made to it instead.
     */
    #[\Override]
    public function createApplication(): Application
    {
        $app = parent::createApplication();
        $database = self::$databases[self::world()] ?? null;
        if ($database !== null) {
            $config = $app->make('config');
            $runs = $config->get('database.connections.'.$config->string('database.default').'.database');
            foreach ((array) $config->get('database.connections') as $name => $connection) {
                if (is_array($connection) && ($connection['database'] ?? null) === $runs) {
                    $config->set("database.connections.{$name}.database", $database);
                }
            }
        }

        return $app;
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        if (! isset(self::$databases[self::world()])) {
            $this->makeOwnDatabase();
        }
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $this->callers = new ScriptedCallerIdentifier;
        $this->permissions = new BackupsPermissions;
        $this->swap(CallerIdentifier::class, $this->callers);
        $this->swap(Authorizer::class, $this->permissions);
        $this->log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $this->log);

        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->swap(SettingsReader::class, $this->settings);

        $this->disk = new FakeDatabaseHostDisk(1 << 50);
        $this->swap(DatabaseHostDisk::class, $this->disk);
        $this->useKey('1:'.bin2hex(random_bytes(32)));
        $this->pluginRoot = $this->newFolder('plugins');
        $this->swap(PluginFolders::class, new PluginFolders([$this->pluginRoot], $this->log));
        $this->code = new CheckoutVersion($this->newFolder('noCheckout'));
        $this->swap(CheckoutVersion::class, $this->code);
        $this->folder = $this->newFolder('backups');
        touch($this->folder.'/'.FolderBackupDestination::MARKER);
        $this->destination = $this->placeDestination($this->folder);
        $this->settings->set(BackupSettings::DESTINATION, $this->destination);
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        if (static::databaseForEachTest()) {
            self::dropOwnDatabase();
        }
    }

    /**
     * Whether each test of the class has a database of its own, and does not share the one in which no
     * test keeps a file: true for a class whose tests keep files.
     */
    protected static function databaseForEachTest(): bool
    {
        return false;
    }

    /**
     * Which database the class's tests run on, by its key: its own test's, or the one the classes that
     * keep no file share.
     */
    private static function world(): string
    {
        return static::databaseForEachTest() ? static::class : self::class;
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
        $this->previousKeys = $previous;
        $this->swap(BackupKeySource::class, new BackupKeySource($text, $previous));
        $this->forgetBackupServices();
    }

    /**
     * Move the server to another database, as an operator moves `MH_DB`: the application is booted again
     * on it, with the test's own callers, permissions, log, settings, disk, keys and plugin folders.
     * Only a class with a database for each test moves, since the class's later tests would be on it.
     *
     * @param  string  $database  The database, which the test made ({@see emptyDatabase()}).
     */
    protected function moveServerTo(string $database): void
    {
        $this->assertTrue(static::databaseForEachTest(), 'Only a class with a database for each test moves its server.');
        $current = self::$databases[self::world()] ?? null;
        if ($current !== null) {
            self::$otherDatabases[self::world()][] = $current;
        }
        self::$otherDatabases[self::world()] = array_values(array_diff(self::$otherDatabases[self::world()] ?? [], [$database]));
        self::$databases[self::world()] = $database;
        $this->rebootApplication();
        $this->bindWorld();
    }

    /**
     * Bind again, on an application booted again, the world {@see setUp()} gave the test. A class that binds
     * more of its own adds it here.
     */
    protected function bindWorld(): void
    {
        $this->swap(CallerIdentifier::class, $this->callers);
        $this->swap(Authorizer::class, $this->permissions);
        $this->swap(LoggerInterface::class, $this->log);
        $this->swap(SettingsReader::class, $this->settings);
        $this->swap(DatabaseHostDisk::class, $this->disk);
        $this->swap(PluginFolders::class, new PluginFolders([$this->pluginRoot], $this->log));
        $this->swap(CheckoutVersion::class, $this->code);
        $this->useKey($this->keyText, $this->previousKeys);
    }

    /**
     * Make the test's backups carry a version of the code: a checkout of its own on a commit.
     *
     * @param  string  $commit  The commit, forty hex digits.
     */
    protected function useCheckout(string $commit): void
    {
        $root = $this->newFolder('checkout');
        mkdir($root.'/.git');
        file_put_contents($root.'/.git/HEAD', $commit."\n");
        $this->code = new CheckoutVersion($root);
        $this->swap(CheckoutVersion::class, $this->code);
        $this->forgetBackupServices();
    }

    /**
     * A new empty database on the database server, of the run's prefix, locked and dropped with the
     * class's own.
     */
    protected function emptyDatabase(): string
    {
        $name = TestRun::PREFIX.bin2hex(random_bytes(12));
        $server = self::$databaseLocks[self::world()];
        $server->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$name]);
        $server->exec('CREATE DATABASE "'.$name.'"');
        self::$otherDatabases[self::world()][] = $name;

        return $name;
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
        $this->swap(PluginFolders::class, new PluginFolders([$this->pluginRoot], $this->log));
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
     * Have the test's destination keep the last backup of each of so many days, with its weekly and its
     * monthly rules off, as an admin sets its settings.
     *
     * @param  int  $days  How many days.
     */
    protected function keepDays(int $days): void
    {
        $administration = $this->app->make(PluginAdministration::class);
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): InstalledPlugin => DB::transaction(function () use ($administration, $days): InstalledPlugin {
            $changed = $administration->changeSettings($this->plugin($this->destination), [
                FolderBackupDestination::KEEP_DAILY_SETTING => $days,
                FolderBackupDestination::KEEP_WEEKLY_SETTING => 0,
                FolderBackupDestination::KEEP_MONTHLY_SETTING => 0,
            ]);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);

            return $changed;
        }));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->forgetBackupServices();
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
        $credential = CredentialType::Token;
        $this->callers->accept($personId->value, new Caller($credential, $personId, $this->ids->next(), [$scope]));
        foreach ($permissions as $permission) {
            $this->permissions->grant($personId, $permission);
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
     * Make the class's database as a copy of the run's migrated template, made the first time, and boot
     * the test's application on it.
     *
     * @throws \RuntimeException When the template's migrations fail.
     */
    private function makeOwnDatabase(): void
    {
        $server = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname=postgres',
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        self::$databaseLocks[self::world()] = $server;
        if (self::$template === null) {
            $this->makeTemplate();
        }
        $name = TestRun::PREFIX.bin2hex(random_bytes(12));
        $server->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$name]);
        $server->exec('CREATE DATABASE "'.$name.'" TEMPLATE "'.self::$template.'"');
        self::$databases[self::world()] = $name;
        if (! static::databaseForEachTest()) {
            register_shutdown_function(static function () use ($server, $name): void {
                $server->exec('DROP DATABASE IF EXISTS "'.$name.'" WITH (FORCE)');
            });
        }
        $this->rebootApplication();
    }

    /**
     * Make the template every class's database is copied from: a database migrated as the mh db
     * commands migrate one, with no connection left open to it. It lives for the run, and is dropped as
     * the run ends; its name is locked meanwhile, so the next run's reaper drops one a killed run left.
     *
     * @throws \RuntimeException When the migrations fail.
     */
    private function makeTemplate(): void
    {
        $name = TestRun::PREFIX.bin2hex(random_bytes(12));
        $server = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname=postgres',
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $server->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$name]);
        $server->exec('CREATE DATABASE "'.$name.'"');
        register_shutdown_function(static function () use ($server, $name): void {
            $server->exec('DROP DATABASE IF EXISTS "'.$name.'" WITH (FORCE)');
        });
        self::$databases[self::world()] = $name;
        $this->rebootApplication();
        $console = $this->app->make(Kernel::class);
        if ($this->app->make(MigrationWindow::class)->during(static fn (): int => $console->call('migrate', ['--force' => true])) !== 0) {
            throw new \RuntimeException('The template of the backups tests\' databases did not migrate: '.$console->output());
        }
        foreach ($this->app->make('db')->getConnections() as $connection) {
            $connection->disconnect();
        }
        unset(self::$databases[self::world()]);
        self::$template = $name;
    }

    /**
     * Close the application's connections and boot it again, on the database the class now has.
     */
    private function rebootApplication(): void
    {
        foreach ($this->app->make('db')->getConnections() as $connection) {
            $connection->disconnect();
        }
        $this->refreshApplication();
        /** @var ConsoleKernel $console The application's own kernel, which the contract names. */
        $console = $this->app->make(Kernel::class);
        $console->rerouteSymfonyCommandEvents();
    }

    /**
     * Drop the class's database, once its tests are done with it, and let its name go.
     */
    private static function dropOwnDatabase(): void
    {
        $names = [...(self::$otherDatabases[self::world()] ?? []), ...(isset(self::$databases[self::world()]) ? [self::$databases[self::world()]] : [])];
        $server = self::$databaseLocks[self::world()] ?? null;
        unset(self::$databases[self::world()], self::$databaseLocks[self::world()], self::$otherDatabases[self::world()]);
        if ($server === null) {
            return;
        }
        foreach ($names as $name) {
            $server->exec('DROP DATABASE IF EXISTS "'.$name.'" WITH (FORCE)');
            $server->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$name]);
        }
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

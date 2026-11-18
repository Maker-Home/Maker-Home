<?php

declare(strict_types=1);

namespace Tests\Feature\Files;

use App\Contracts\ActorContext;
use App\Contracts\HookAnnouncer;
use App\Contracts\SettingsReader;
use App\Enums\Files\StoredFileType;
use App\Enums\Integrations\PluginState;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Services\Files\StoredFiles;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Files\FilePurpose;
use App\Support\Files\FilePurposes;
use App\Support\Files\FileRefused;
use App\Support\Files\FilesQueue;
use App\Support\Files\FilesSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Database\Fixtures\PersonFixture;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Plugins\LocalDisk\LocalDiskStorage;
use Psr\Log\LoggerInterface;
use Tests\Support\Api\RecordingHookAnnouncer;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;
use Tests\Support\StaticSettings;
use Tests\TestCase;

/**
 * The base of the files part's tests: each test has a local disk store of its own, a copy of the local
 * disk plugin under a name of its own writing to a folder of its own, turned on and named in the
 * settings; two purposes of its own, a person's pictures kept as they are and a person's papers kept
 * encrypted; a queue of its own for the part's jobs; a person acting; hooks recorded; and a log in
 * memory. The run's database keeps what every earlier test made, so a test reads only what its own
 * records and its own folder hold.
 */
abstract class FilesTestCase extends TestCase
{
    /** The test's purpose kept as it is: a person's pictures. */
    protected const string PICTURES = 'testPictures';

    /** The test's purpose kept encrypted: a person's papers. */
    protected const string PAPERS = 'testPapers';

    /** The largest picture the test's purpose takes. */
    protected const int PICTURE_LIMIT = 300_000;

    /** A PNG's first bytes. */
    protected const string PNG = "\x89PNG\r\n\x1A\n\0\0\0\rIHDR";

    protected FakeActorContext $actors;

    protected StaticSettings $settings;

    protected PersonFixture $people;

    protected MemoryLogger $log;

    protected PublicIdGenerator $ids;

    /** The folder the test's store writes to. */
    protected string $folder;

    /** The test's store, as installed; not set where {@see placesStorageFirst()} says none is placed. */
    protected InstalledPlugin $storage;

    /** The test's own queue for the part's jobs. */
    protected string $queue;

    /** The folder that holds the test's plugin folders. */
    protected string $pluginRoot;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->actors = new FakeActorContext(FakeActorContext::person());
        $this->app->instance(ActorContext::class, $this->actors);
        $this->app->instance(HookAnnouncer::class, new RecordingHookAnnouncer($this->app->make(ConnectionInterface::class)));
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $this->settings);
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $this->people = $this->app->make(PersonFixture::class);
        $this->queue = 'test-'.$this->ids->next()->value;
        $this->app->instance(FilesQueue::class, new FilesQueue($this->queue));

        $purposes = $this->app->make(FilePurposes::class);
        $purposes->declare(new FilePurpose(self::PICTURES, Person::class, [StoredFileType::Png, StoredFileType::Jpeg], self::PICTURE_LIMIT, false));
        $purposes->declare(new FilePurpose(self::PAPERS, Person::class, [StoredFileType::Pdf, StoredFileType::Text], 10_000_000, true));

        $this->pluginRoot = $this->newFolder('plugins');
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->pluginRoot], $this->log));
        $this->folder = $this->newFolder('files');
        if ($this->placesStorageFirst()) {
            $this->storage = $this->placeStorage($this->folder);
            $this->settings->set(FilesSettings::PLUGIN, $this->storage->id->value);
        }
    }

    /**
     * Whether the test's store is placed, turned on and named before the test begins; a test that starts
     * with no storage plugin in use says not.
     */
    protected function placesStorageFirst(): bool
    {
        return true;
    }

    /**
     * Install a copy of the local disk plugin under a name of its own, writing to a folder, and turn it
     * on as an admin would.
     *
     * @param  string  $folder  Its folder setting.
     * @param  array<string, mixed>  $changes  What its manifest says otherwise.
     */
    protected function placeStorage(string $folder, array $changes = []): InstalledPlugin
    {
        $name = 'Disk'.$this->ids->next()->value;
        mkdir($this->pluginRoot.'/'.$name);
        $manifest = json_decode((string) file_get_contents(base_path('plugins/LocalDisk/manifest.json')), true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        file_put_contents($this->pluginRoot.'/'.$name.'/manifest.json', json_encode([...$manifest, 'name' => $name, ...$changes], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        // The admin's next request reads the folders afresh and finds the one just placed.
        $this->app->make(PluginFolders::class)->readAgain();

        $administration = $this->app->make(PluginAdministration::class);

        return DB::transaction(function () use ($administration, $name, $folder): InstalledPlugin {
            $changed = $administration->changeSettings($this->installed($name), [LocalDiskStorage::FOLDER_SETTING => $folder]);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);
            $changed = $administration->changeState($this->installed($name), PluginState::InUse);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);

            return $changed;
        });
    }

    /**
     * Install another copy of the local disk plugin and put it in use as an admin would in another
     * process: through a registry that reads the plugin folders on its own, so the folders this process
     * read are not read again by it, as a worker's are not when an admin acts on the server.
     *
     * @param  string  $folder  Its folder setting.
     */
    protected function placeStorageElsewhere(string $folder): InstalledPlugin
    {
        $name = 'Disk'.$this->ids->next()->value;
        mkdir($this->pluginRoot.'/'.$name);
        $manifest = json_decode((string) file_get_contents(base_path('plugins/LocalDisk/manifest.json')), true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        file_put_contents($this->pluginRoot.'/'.$name.'/manifest.json', json_encode([...$manifest, 'name' => $name], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $registry = $this->app->make(PluginRegistry::class, ['folders' => new PluginFolders([$this->pluginRoot], $this->log)]);
        $administration = $this->app->make(PluginAdministration::class, ['registry' => $registry]);
        $installed = function () use ($registry, $name): InstalledPlugin {
            foreach ($registry->installed() as $plugin) {
                if ($plugin->name() === $name) {
                    return $plugin;
                }
            }
            $this->fail("No plugin {$name} is installed.");
        };

        return DB::transaction(function () use ($administration, $installed, $folder): InstalledPlugin {
            $changed = $administration->changeSettings($installed(), [LocalDiskStorage::FOLDER_SETTING => $folder]);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);
            $changed = $administration->changeState($installed(), PluginState::InUse);
            $this->assertInstanceOf(InstalledPlugin::class, $changed);

            return $changed;
        });
    }

    /**
     * Give a plugin a state as an admin would.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  PluginState  $state  Its new state.
     */
    protected function changeState(InstalledPlugin $plugin, PluginState $state): InstalledPlugin|Refusal
    {
        $administration = $this->app->make(PluginAdministration::class);

        return DB::transaction(fn (): InstalledPlugin|Refusal => $administration->changeState($this->installed($plugin->name()), $state));
    }

    /**
     * An installed plugin, as the registry reads it now, by name.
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
     * Keep a file for a person in a transaction of its own, as an operation would.
     *
     * @param  string  $purpose  What it is for.
     * @param  Person  $owner  Whose it is.
     * @param  string  $bytes  What it holds.
     */
    protected function keep(string $purpose, Person $owner, string $bytes): StoredFile|FileRefused|Refusal
    {
        $files = $this->app->make(StoredFiles::class);

        return DB::transaction(fn (): StoredFile|FileRefused|Refusal => $files->keep($purpose, $owner, $this->stream($bytes)));
    }

    /**
     * Keep a file that must be kept.
     *
     * @param  string  $purpose  What it is for.
     * @param  Person  $owner  Whose it is.
     * @param  string  $bytes  What it holds.
     */
    protected function kept(string $purpose, Person $owner, string $bytes): StoredFile
    {
        $file = $this->keep($purpose, $owner, $bytes);
        $this->assertInstanceOf(StoredFile::class, $file);

        return $file;
    }

    /**
     * A picture of some size: a PNG's first bytes, then random ones.
     *
     * @param  int  $bytes  Its size.
     */
    protected function picture(int $bytes = 4096): string
    {
        $rest = $bytes - strlen(self::PNG);

        return $rest > 0 ? self::PNG.random_bytes($rest) : substr(self::PNG, 0, max(0, $bytes));
    }

    /**
     * A stream that holds some bytes.
     *
     * @param  string  $bytes  What it holds.
     */
    protected function stream(string $bytes): \SplFileObject
    {
        $stream = new \SplFileObject('php://temp', 'w+b');
        $stream->fwrite($bytes);
        $stream->rewind();

        return $stream;
    }

    /**
     * Every file the test's folder holds, by location.
     *
     * @return list<string>
     */
    protected function folderFiles(): array
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $this->assertInstanceOf(\SplFileInfo::class, $file);
            if ($file->isFile()) {
                $found[] = substr($file->getPathname(), strlen($this->folder) + 1);
            }
        }
        sort($found);

        return $found;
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
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Files;

use App\Contracts\ActorContext;
use App\Contracts\HookAnnouncer;
use App\Contracts\SettingsReader;
use App\Enums\Files\StoredFileType;
use App\Enums\Integrations\ProviderState;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Services\Files\StoredFiles;
use App\Services\Integrations\ProviderAdministration;
use App\Services\Integrations\ProviderFolders;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Files\FilePurpose;
use App\Support\Files\FilePurposes;
use App\Support\Files\FileRefused;
use App\Support\Files\FilesQueue;
use App\Support\Files\FilesSettings;
use App\Support\Integrations\InstalledProvider;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Database\Fixtures\PersonFixture;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Providers\LocalDisk\LocalDiskStorage;
use Psr\Log\LoggerInterface;
use Tests\Support\Api\RecordingHookAnnouncer;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;
use Tests\Support\StaticSettings;
use Tests\TestCase;

/**
 * The base of the files part's tests: each test has a local disk store of its own, a copy of the local
 * disk provider under a name of its own writing to a folder of its own, turned on and named in the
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

    /** The test's store, as installed. */
    protected InstalledProvider $storage;

    /** The test's own queue for the part's jobs. */
    protected string $queue;

    /** The folder that holds the test's provider folders. */
    private string $providerRoot;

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

        $this->providerRoot = $this->newFolder('providers');
        $this->folder = $this->newFolder('files');
        $this->storage = $this->placeStorage($this->folder);
        $this->settings->set(FilesSettings::PROVIDER, $this->storage->id->value);
    }

    /**
     * Install a copy of the local disk provider under a name of its own, writing to a folder, and turn it
     * on as an admin would.
     *
     * @param  string  $folder  Its folder setting.
     * @param  array<string, mixed>  $changes  What its manifest says otherwise.
     */
    protected function placeStorage(string $folder, array $changes = []): InstalledProvider
    {
        $name = 'Disk'.$this->ids->next()->value;
        mkdir($this->providerRoot.'/'.$name);
        $manifest = json_decode((string) file_get_contents(base_path('providers/LocalDisk/manifest.json')), true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        file_put_contents($this->providerRoot.'/'.$name.'/manifest.json', json_encode([...$manifest, 'name' => $name, ...$changes], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->app->instance(ProviderFolders::class, new ProviderFolders([$this->providerRoot], $this->log));
        $this->app->forgetInstance(ProviderRegistry::class);
        $this->app->forgetInstance(StoredFiles::class);

        $administration = $this->app->make(ProviderAdministration::class);

        return DB::transaction(function () use ($administration, $name, $folder): InstalledProvider {
            $changed = $administration->changeSettings($this->installed($name), [LocalDiskStorage::FOLDER_SETTING => $folder]);
            $this->assertInstanceOf(InstalledProvider::class, $changed);
            $changed = $administration->changeState($this->installed($name), ProviderState::InUse);
            $this->assertInstanceOf(InstalledProvider::class, $changed);

            return $changed;
        });
    }

    /**
     * Give a provider a state as an admin would.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  ProviderState  $state  Its new state.
     */
    protected function changeState(InstalledProvider $provider, ProviderState $state): InstalledProvider|Refusal
    {
        $administration = $this->app->make(ProviderAdministration::class);

        return DB::transaction(fn (): InstalledProvider|Refusal => $administration->changeState($this->installed($provider->name()), $state));
    }

    /**
     * An installed provider, as the registry reads it now, by name.
     *
     * @param  string  $name  Its name.
     */
    protected function installed(string $name): InstalledProvider
    {
        foreach ($this->app->make(ProviderRegistry::class)->installed() as $provider) {
            if ($provider->name() === $name) {
                return $provider;
            }
        }
        $this->fail("No provider {$name} is installed.");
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

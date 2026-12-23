<?php

declare(strict_types=1);

namespace Plugins\LocalDisk\Tests;

use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\StorageInterface;
use App\Contracts\Capabilities\StorageObject;
use App\Contracts\Capabilities\StoredObject;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\StorageAbility;
use App\Support\Backups\ApplicationFolders;
use App\Support\Integrations\PluginManifest;
use App\Support\Refusal;
use Plugins\LocalDisk\LocalDiskStorage;
use Tests\Support\Integrations\Conformance\StorageInterfaceConformance;
use Tests\Support\Integrations\MemoryPluginStore;

/**
 * The local disk store (`docs/reference/pluginsAndHooks.md`, SEC-17, CNT-3) passes the `storageInterface`
 * conformance suite with the abilities its manifest declares, keeps each object under its name inside
 * its folder and nowhere else, refuses a folder inside the application's own, never lets a link inside
 * the folder lead out of it, and never leaves a copy cut short standing as an object.
 */
final class LocalDiskStorageTest extends StorageInterfaceConformance
{
    /** The folder the store under test writes to. */
    private string $folder;

    /** A folder standing for the application's own. */
    private string $application;

    /**
     * Make the folder the store writes to, and one standing for the application's own.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = $this->makeFolder('localDisk');
        $this->application = $this->makeFolder('application');
    }

    /**
     * A store writing to the test's own folder.
     */
    #[\Override]
    protected function plugin(): StorageInterface
    {
        return $this->storeWriting($this->folder);
    }

    /**
     * The abilities the plugin's manifest declares.
     *
     * @return list<StorageAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        $manifest = PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'LocalDisk');
        $declared = [];
        foreach (StorageAbility::cases() as $ability) {
            if ($manifest->declares($ability)) {
                $declared[] = $ability;
            }
        }

        return $declared;
    }

    /**
     * The manifest names this class declares its ability and runs on a developers machine.
     */
    public function test_the_manifest_names_this_class_declares_its_ability_and_runs_on_a_developers_machine(): void
    {
        $manifest = PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'LocalDisk');

        $this->assertSame(LocalDiskStorage::class, $manifest->class);
        $this->assertSame([StorageAbility::Lists], $this->abilities());
        $this->assertNotNull($manifest->setting(LocalDiskStorage::FOLDER_SETTING));
        $this->assertTrue($manifest->local);
        $this->assertSame([ApplicationFolders::class], $manifest->services, 'It names no way out of this machine.');
    }

    /**
     * An object is kept under its name inside the folder and nothing is left beside it.
     */
    public function test_an_object_is_kept_under_its_name_inside_the_folder_and_nothing_is_left_beside_it(): void
    {
        $entry = $this->plugin()->put($this->object('ab/cd/object', 'the bytes'));

        $this->assertInstanceOf(StoredObject::class, $entry);
        $this->assertSame('ab/cd/object', $entry->path);
        $this->assertSame('the bytes', file_get_contents($this->folder.'/ab/cd/object'));
        $this->assertSame(['object'], array_values(array_diff(scandir($this->folder.'/ab/cd') ?: [], ['.', '..'])), 'No copy in progress is left behind.');
    }

    /**
     * A removed object takes the folders it leaves empty with it and no others.
     */
    public function test_a_removed_object_takes_the_folders_it_leaves_empty_with_it_and_no_others(): void
    {
        $store = $this->plugin();
        $kept = $store->put($this->object('ab/cd/kept', 'kept'));
        $removed = $store->put($this->object('ab/ef/removed', 'removed'));
        $this->assertInstanceOf(StoredObject::class, $kept);
        $this->assertInstanceOf(StoredObject::class, $removed);

        $this->assertTrue($store->delete($removed));

        $this->assertDirectoryDoesNotExist($this->folder.'/ab/ef');
        $this->assertFileExists($this->folder.'/ab/cd/kept');
        $this->assertDirectoryExists($this->folder);
    }

    /**
     * A climbing name writes nothing anywhere.
     */
    public function test_a_climbing_name_writes_nothing_anywhere(): void
    {
        $parent = dirname($this->folder);
        $before = scandir($parent) ?: [];

        $put = $this->plugin()->put($this->object('../escaped-'.bin2hex(random_bytes(4)), 'bytes'));

        $this->assertInstanceOf(Refusal::class, $put);
        $this->assertSame(RefusalCode::InvalidArgument, $put->code);
        $this->assertSame($before, scandir($parent) ?: []);
        $this->assertSame([], array_values(array_diff(scandir($this->folder) ?: [], ['.', '..'])));
    }

    /**
     * A link inside the folder that leads out of it is refused.
     */
    public function test_a_link_inside_the_folder_that_leads_out_of_it_is_refused(): void
    {
        $elsewhere = $this->makeFolder('elsewhere');
        file_put_contents($elsewhere.'/secret', 'not the store\'s');
        symlink($elsewhere, $this->folder.'/link');
        symlink($elsewhere.'/secret', $this->folder.'/fileLink');
        $store = $this->plugin();

        $put = $store->put($this->object('link/planted', 'bytes'));
        $opened = $store->readStream(new StoredObject('link/secret', 15, hash('sha256', 'not the store\'s')));
        $linked = $store->readStream(new StoredObject('fileLink', 15, hash('sha256', 'not the store\'s')));

        $this->assertInstanceOf(Refusal::class, $put);
        $this->assertSame(RefusalCode::InvalidArgument, $put->code);
        $this->assertFileDoesNotExist($elsewhere.'/planted');
        $this->assertInstanceOf(Refusal::class, $opened);
        $this->assertSame(RefusalCode::InvalidArgument, $opened->code);
        $this->assertInstanceOf(Refusal::class, $linked);
        $this->assertSame(RefusalCode::InvalidArgument, $linked->code);
    }

    /**
     * A name through a link inside the folder makes no folder outside it, at any depth.
     */
    public function test_a_name_through_a_link_inside_the_folder_makes_no_folder_outside_it_at_any_depth(): void
    {
        $elsewhere = $this->makeFolder('elsewhere');
        symlink($elsewhere, $this->folder.'/link');
        $store = $this->plugin();

        $deep = $store->put($this->object('link/sub/planted', 'bytes'));
        $deeper = $store->put($this->object('link/sub/more/planted', 'bytes'));

        $this->assertSame(RefusalCode::InvalidArgument, $this->refusalCode($deep));
        $this->assertSame(RefusalCode::InvalidArgument, $this->refusalCode($deeper));
        $this->assertSame([], array_values(array_diff(scandir($elsewhere) ?: [], ['.', '..'])), 'Nothing was made outside the folder.');
    }

    /**
     * A folder swapped for a link after the name was checked is caught at the use.
     */
    public function test_a_file_reached_through_a_link_placed_after_it_was_kept_is_not_given_back(): void
    {
        $store = $this->plugin();
        $entry = $store->put($this->object('ab/cd/object', 'the bytes'));
        $this->assertInstanceOf(StoredObject::class, $entry);
        $elsewhere = $this->makeFolder('elsewhere');
        mkdir($elsewhere.'/cd');
        file_put_contents($elsewhere.'/cd/object', 'the bytes');
        rename($this->folder.'/ab', $this->folder.'/moved');
        symlink($elsewhere, $this->folder.'/ab');

        $this->assertSame(RefusalCode::InvalidArgument, $this->refusalCode($store->readStream($entry)));
        $this->assertSame(RefusalCode::InvalidArgument, $this->refusalCode($store->exists($entry)));
        $this->assertSame(RefusalCode::InvalidArgument, $this->refusalCode($store->delete($entry)));
        $this->assertFileExists($elsewhere.'/cd/object');
    }

    /**
     * Each folder the store makes takes the mode of the store's own folder, so every account that may
     * use the store reaches what another put there.
     */
    public function test_each_folder_the_store_makes_takes_the_mode_of_its_own_folder(): void
    {
        foreach ([0o700, 0o777] as $mode) {
            $folder = $this->makeFolder('mode');
            chmod($folder, $mode);
            $store = $this->storeWriting($folder);

            $this->assertInstanceOf(StoredObject::class, $store->put($this->object('ab/cd/object', 'bytes')));

            clearstatcache();
            $this->assertSame($mode, fileperms($folder.'/ab') & 0o777, sprintf('%o', $mode));
            $this->assertSame($mode, fileperms($folder.'/ab/cd') & 0o777, sprintf('%o', $mode));
        }
    }

    /**
     * A put whose stream fails part way leaves no copy of it behind, hidden or not.
     */
    public function test_a_put_whose_stream_fails_part_way_leaves_no_copy_behind(): void
    {
        $failing = new class('php://temp', 'w+b') extends \SplFileObject
        {
            /** How many parts it has given. */
            private int $given = 0;

            /**
             * One part, then a failure, as a disk or a stream that gives out part way would.
             *
             * @param  int  $length  How many bytes.
             *
             * @throws \RuntimeException On the second part.
             */
            #[\Override]
            public function fread(int $length): string
            {
                if ($this->given++ > 0) {
                    throw new \RuntimeException('The stream gave out part way.');
                }

                return str_repeat('x', $length);
            }

            /**
             * It never ends of itself.
             */
            #[\Override]
            public function eof(): bool
            {
                return false;
            }
        };
        $failure = null;

        try {
            $this->plugin()->put(new StorageObject('ab/failed', $failing, 200_000, hash('sha256', 'whatever')));
        } catch (\RuntimeException $thrown) {
            $failure = $thrown->getMessage();
        }

        $this->assertSame('The stream gave out part way.', $failure);
        $this->assertSame([], array_values(array_diff(scandir($this->folder.'/ab') ?: [], ['.', '..'])), 'The hidden copy is removed.');
    }

    /**
     * A copy that does not match its checksum is refused and not kept.
     */
    public function test_a_copy_that_does_not_match_its_checksum_is_refused_and_not_kept(): void
    {
        $object = $this->object('ab/mismatch', 'the real bytes');
        $wrong = new StorageObject($object->path, $object->content, $object->sizeBytes, hash('sha256', 'other bytes'));

        $put = $this->plugin()->put($wrong);

        $this->assertInstanceOf(Refusal::class, $put);
        $this->assertSame(RefusalCode::Unavailable, $put->code);
        $this->assertSame([], array_values(array_diff(scandir($this->folder.'/ab') ?: [], ['.', '..'])));
    }

    /**
     * A folder inside the applications own is refused and nothing is written.
     */
    public function test_a_folder_inside_the_applications_own_is_refused_and_nothing_is_written(): void
    {
        $inside = $this->application.'/files';
        mkdir($inside);
        $store = $this->storeWriting($inside);

        $put = $store->put($this->object('ab/refused', 'bytes'));
        $test = $store->selfTest();

        $this->assertInstanceOf(Refusal::class, $put);
        $this->assertSame(RefusalCode::Unavailable, $put->code);
        $this->assertStringContainsString("inside the application's own folder", $put->message);
        $this->assertFalse($test->passed);
        $this->assertSame([], array_values(array_diff(scandir($inside) ?: [], ['.', '..'])));
    }

    /**
     * A folder that is not set not absolute or missing is refused by name.
     */
    public function test_a_folder_that_is_not_set_not_absolute_or_missing_is_refused_by_name(): void
    {
        $unset = new LocalDiskStorage(new PluginContext('LocalDisk', new PluginSettings([]), new MemoryPluginStore), new ApplicationFolders([$this->application]));

        $this->assertSame('No folder is set for stored files.', $this->refusalOf($unset));
        $this->assertStringContainsString('is not an absolute path', $this->refusalOf($this->storeWriting('relative/folder')));
        $this->assertStringContainsString('does not exist', $this->refusalOf($this->storeWriting($this->folder.'/missing')));
    }

    /**
     * Its own test passes for a folder it can write and leaves nothing there.
     */
    public function test_its_own_test_passes_for_a_folder_it_can_write_and_leaves_nothing_there(): void
    {
        $outcome = $this->storeWriting($this->folder)->selfTest();

        $this->assertTrue($outcome->passed);
        $this->assertSame([], array_values(array_diff(scandir($this->folder) ?: [], ['.', '..'])));
    }

    /**
     * A copy a killed put left is listed, for the comparison with the records to name, and never opened.
     */
    public function test_a_copy_a_killed_put_left_is_listed_and_never_opened(): void
    {
        mkdir($this->folder.'/ab');
        file_put_contents($this->folder.'/ab/.object.0123456789ab.partial', 'half a file');
        file_put_contents($this->folder.'/ab/.hidden', 'not a copy of a put');
        $store = $this->plugin();

        $this->assertSame(['ab/.object.0123456789ab.partial'], $store->list(null, 100), 'Listed, so nothing of a file stays unnamed; any other hidden file is not.');
        $this->assertSame(RefusalCode::InvalidArgument, $this->refusalCode($store->readStream(new StoredObject('ab/.object.0123456789ab.partial', 11, hash('sha256', 'half a file')))));
    }

    /**
     * A put removes the copies in its folder that nothing has written for longer than any file is moved
     * for, and leaves one being written.
     */
    public function test_a_put_removes_the_abandoned_copies_in_its_folder_and_leaves_one_being_written(): void
    {
        mkdir($this->folder.'/ab/cd', 0o700, true);
        mkdir($this->folder.'/ef');
        $abandoned = $this->folder.'/ab/cd/.other.0123456789ab.partial';
        $writing = $this->folder.'/ab/cd/.another.ba9876543210.partial';
        $elsewhere = $this->folder.'/ef/.other.0123456789ab.partial';
        foreach ([$abandoned, $writing, $elsewhere] as $copy) {
            file_put_contents($copy, 'half a file');
        }
        touch($abandoned, time() - LocalDiskStorage::ABANDONED_SECONDS - 60);
        touch($elsewhere, time() - LocalDiskStorage::ABANDONED_SECONDS - 60);

        $this->assertInstanceOf(StoredObject::class, $this->plugin()->put($this->object('ab/cd/object', 'the bytes')));

        $this->assertFileDoesNotExist($abandoned);
        $this->assertFileExists($writing, 'A copy written lately may be another put\'s, still being written.');
        $this->assertFileExists($elsewhere, 'Only the folder the put lands in is looked at.');
    }

    /**
     * A store writing to a folder, as the registry would make it.
     *
     * @param  string  $folder  The folder setting.
     */
    private function storeWriting(string $folder): LocalDiskStorage
    {
        return new LocalDiskStorage(
            new PluginContext('LocalDisk', new PluginSettings([LocalDiskStorage::FOLDER_SETTING => $folder]), new MemoryPluginStore),
            new ApplicationFolders([$this->application]),
        );
    }

    /**
     * The message of the refusal a store gives when asked to keep something.
     *
     * @param  LocalDiskStorage  $store  The store.
     */
    private function refusalOf(LocalDiskStorage $store): string
    {
        $put = $store->put($this->object('ab/refused', 'bytes'));
        $this->assertInstanceOf(Refusal::class, $put);

        return $put->message;
    }

    /**
     * The code of an answer that must be a refusal.
     *
     * @param  StoredObject|\SplFileObject|bool|Refusal  $result  The answer.
     */
    private function refusalCode(StoredObject|\SplFileObject|bool|Refusal $result): RefusalCode
    {
        $this->assertInstanceOf(Refusal::class, $result);

        return $result->code;
    }

    /**
     * A new folder of the run's own.
     *
     * @param  string  $stem  Its name's stem.
     */
    private function makeFolder(string $stem): string
    {
        $folder = sys_get_temp_dir().'/'.$stem.'-'.bin2hex(random_bytes(6));
        mkdir($folder, 0o700);

        return (string) realpath($folder);
    }
}

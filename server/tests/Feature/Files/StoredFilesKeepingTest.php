<?php

declare(strict_types=1);

namespace Tests\Feature\Files;

use App\Contracts\Capabilities\StorageEntry;
use App\Contracts\Capabilities\StorageObject;
use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Files\StoredFiles;
use App\Support\Audit\RecordGone;
use App\Support\Backups\ApplicationFolders;
use App\Support\Files\FilesSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Plugins\LocalDisk\LocalDiskStorage;
use Tests\Support\Files\WatchingStoragePlugin;

/**
 * Where a file is kept and put back (docs/design.md SEC-17, INT-15, OPS-3): a file is never kept for a
 * record deleted or merged before its change, a record holding a file is not deleted however quietly,
 * what the file passes through on its way to the plugin has no name a killed process could leave
 * behind, a copy a killed put left at the plugin is named by the comparison with the records, and a
 * plugin wound down to history only, which still keeps files, is given them back by a restore.
 */
final class StoredFilesKeepingTest extends FilesTestCase
{
    public function test_a_file_is_not_kept_for_a_person_merged_into_another_before_its_change(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $gone = null;
        try {
            $this->keep(self::PICTURES, $merged, $this->picture());
        } catch (RecordGone $thrown) {
            $gone = $thrown;
        }

        $this->assertNotNull($gone, 'The file would stand on the person merged away, which no part reads.');
        $this->assertSame(0, DB::table('stored_files')->where('owner_id', $merged->id)->count());
        $this->assertSame([], $this->folderFiles(), 'Nothing was put.');
    }

    public function test_a_file_is_not_kept_for_a_record_deleted_before_its_change(): void
    {
        $person = $this->people->person();
        $loaded = (new Person)->newQuery()->whereKey($person->id)->firstOrFail();
        DB::transaction(static function () use ($person): void {
            foreach ((new ContactPoint)->newQuery()->where('person_id', $person->id)->get() as $point) {
                $point->delete();
            }
            $person->delete();
        });

        $this->expectException(RecordGone::class);

        $this->keep(self::PICTURES, $loaded, $this->picture());
    }

    public function test_a_record_that_holds_a_file_is_not_deleted_quietly_either(): void
    {
        $person = $this->people->person();
        $this->kept(self::PICTURES, $person, $this->picture());

        $refused = null;
        try {
            DB::transaction(static function () use ($person): void {
                // Nothing else holds the person, so only the guard stands in the way.
                foreach ((new ContactPoint)->newQuery()->where('person_id', $person->id)->get() as $point) {
                    $point->delete();
                }
                $person->deleteQuietly();
            });
        } catch (\LogicException $mistake) {
            $refused = $mistake->getMessage();
        }

        $this->assertSame('A Person that holds 1 stored files is not deleted: its part removes them first, with StoredFiles::removeAllOf().', $refused, 'The audited delete asks, with no model event.');
        $this->assertSame(1, DB::table('people')->where('id', $person->id)->count());
    }

    public function test_a_file_on_its_way_to_the_plugin_stands_under_no_name_a_killed_process_would_leave(): void
    {
        $watching = $this->watchStorage();

        $this->kept(self::PICTURES, $this->people->person(), $this->picture());
        $this->kept(self::PAPERS, $this->people->person(), '%PDF-1.7 '.random_bytes(64));

        $this->assertSame([false, false], $watching->named, 'Its copy is unlinked as soon as it is opened, so it goes with the process.');
    }

    public function test_a_copy_a_killed_put_left_at_the_plugin_is_named_by_the_comparison_with_the_records(): void
    {
        $this->kept(self::PICTURES, $this->people->person(), $this->picture());
        mkdir($this->folder.'/ab/cd', 0o700, true);
        file_put_contents($this->folder.'/ab/cd/.0123abcd.0123456789ab.partial', 'half a file');

        $this->assertSame(['ab/cd/.0123abcd.0123456789ab.partial'], $this->app->make(StoredFiles::class)->unrecorded($this->storage));
    }

    public function test_a_plugin_wound_down_to_history_only_is_given_its_files_back_and_one_that_is_off_is_not(): void
    {
        $bytes = $this->picture();
        $file = $this->kept(self::PICTURES, $this->people->person(), $bytes);
        $this->settings->set(FilesSettings::PLUGIN, '');
        $inUse = $this->placeStorage($this->newFolder('files'));
        $this->settings->set(FilesSettings::PLUGIN, $inUse->id->value);
        $this->assertInstanceOf(InstalledPlugin::class, $this->changeState($this->storage, PluginState::Closing));
        $this->assertInstanceOf(InstalledPlugin::class, $this->changeState($this->installed($this->storage->name()), PluginState::HistoryOnly));
        unlink($this->folder.'/'.$file->location);
        $files = $this->app->make(StoredFiles::class);

        $put = $files->putKept($file->plugin_id, new StorageObject($file->location, $this->stream($bytes), $file->kept_size_bytes, $file->kept_sha256));

        $this->assertInstanceOf(StorageEntry::class, $put, 'A lost disk\'s files go back to the plugin that keeps them, wound down or not.');
        $this->assertSame($bytes, file_get_contents($this->folder.'/'.$file->location));

        $other = $this->placeStorage($this->newFolder('files'));
        $this->assertInstanceOf(InstalledPlugin::class, $this->changeState($other, PluginState::Off));
        $refused = $files->putKept((int) $other->recordId, new StorageObject('ab/cd/object', $this->stream($bytes), strlen($bytes), hash('sha256', $bytes)));
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::Unavailable, $refused->code, 'A plugin that is off is handed to nothing.');
    }

    /**
     * Have the registry make the test's store wrapped in one that watches what it is handed.
     */
    private function watchStorage(): WatchingStoragePlugin
    {
        $watching = null;
        $this->app->bind(LocalDiskStorage::class, static function (Container $app, array $parameters) use (&$watching): WatchingStoragePlugin {
            $watching ??= new WatchingStoragePlugin(new LocalDiskStorage($parameters['context'], $app->make(ApplicationFolders::class)));

            return $watching;
        });
        $this->app->forgetInstance(StoredFiles::class);
        $this->kept(self::PICTURES, $this->people->person(), $this->picture());
        $this->assertInstanceOf(WatchingStoragePlugin::class, $watching);
        $watching->named = [];

        return $watching;
    }
}

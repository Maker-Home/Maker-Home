<?php

declare(strict_types=1);

namespace Tests\Feature\Files;

use App\Models\Files\StoredFile;
use App\Services\Files\StoredFiles;
use App\Support\Files\FilesSettings;
use App\Support\Files\OpenedFile;

/**
 * The file store asks which storage plugin the setting names at each call (docs/design.md SEC-17,
 * INT-2): a store made before an admin put another storage plugin in use and named it in the setting,
 * in another process, as a worker's is, keeps the next file with the plugin named now, and a file kept
 * with the first is still opened at the plugin that keeps it.
 */
final class StoredFilesPluginChangeTest extends FilesTestCase
{
    public function test_the_setting_changed_to_another_plugin_after_the_store_was_made_sends_the_next_file_there(): void
    {
        $files = $this->app->make(StoredFiles::class);
        $person = $this->people->person();
        $first = $this->keep(self::PICTURES, $person, $this->picture());
        $this->assertInstanceOf(StoredFile::class, $first);
        $folder = $this->newFolder('files');

        $other = $this->placeStorageElsewhere($folder);
        $this->settings->set(FilesSettings::PLUGIN, $other->id->value);
        $next = $this->keep(self::PICTURES, $person, $this->picture());
        $opened = $files->open(self::PICTURES, $person, $first->public_id);

        $this->assertSame($this->storage->recordId, $first->plugin_id);
        $this->assertInstanceOf(StoredFile::class, $next);
        $this->assertSame($other->recordId, $next->plugin_id);
        $this->assertFileExists($folder.'/'.$next->location);
        $this->assertInstanceOf(OpenedFile::class, $opened, 'A file is opened at the plugin that keeps it, whatever the setting names now.');
    }
}

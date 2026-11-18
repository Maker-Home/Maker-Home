<?php

declare(strict_types=1);

namespace Tests\Feature\Files;

use App\Enums\Catalogue\RefusalCode;
use App\Models\Files\StoredFile;
use App\Support\Refusal;

/**
 * The file store asks whether a storage plugin is in use at each call (docs/design.md SEC-17, INT-2):
 * with none in use a file is refused, and a store made then keeps the next file with the one an admin
 * puts in use after, in another process, as a worker's store does, with no restart.
 */
final class StoredFilesPluginInUseLaterTest extends FilesTestCase
{
    public function test_with_no_storage_plugin_in_use_a_file_is_refused(): void
    {
        $refused = $this->keep(self::PICTURES, $this->people->person(), $this->picture());

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::Unavailable, $refused->code);
        $this->assertSame('No storage plugin is in use, so no file can be kept.', $refused->message);
    }

    public function test_a_storage_plugin_put_in_use_after_the_store_was_made_keeps_the_next_file(): void
    {
        $person = $this->people->person();
        $before = $this->keep(self::PICTURES, $person, $this->picture());

        $later = $this->placeStorageElsewhere($this->folder);
        $file = $this->keep(self::PICTURES, $person, $this->picture());

        $this->assertInstanceOf(Refusal::class, $before);
        $this->assertInstanceOf(StoredFile::class, $file);
        $this->assertSame($later->recordId, $file->plugin_id);
        $this->assertSame([$file->location], $this->folderFiles());
    }

    /**
     * No storage plugin is in use when the test begins.
     */
    #[\Override]
    protected function placesStorageFirst(): bool
    {
        return false;
    }
}

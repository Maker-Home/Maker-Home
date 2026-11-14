<?php

declare(strict_types=1);

namespace App\Support\Files;

use App\Contracts\Capabilities\StorageEntry;

/**
 * One stored file as a database records it, for a backup of the files and its restore (docs/design.md
 * OPS-3, OPS-35): the plugin that keeps it and where, with the size and SHA-256 of what is kept, and the
 * file's own id and purpose, by which a person is told which file it is.
 */
final readonly class RecordedFile
{
    /**
     * @param  int  $pluginRecordId  The record of the plugin that keeps it.
     * @param  StorageEntry  $entry  Where that plugin keeps it, with the size and SHA-256 of what is kept.
     * @param  string  $fileId  The file's public id.
     * @param  string  $purpose  What it is kept for.
     */
    public function __construct(
        public int $pluginRecordId,
        public StorageEntry $entry,
        public string $fileId,
        public string $purpose,
    ) {}

    /**
     * The key it is matched to a file of a backup by: the plugin's record and the location.
     */
    public function key(): string
    {
        return $this->pluginRecordId.'/'.$this->entry->location;
    }

    /**
     * The file, in words for a person: its id and its purpose.
     */
    public function named(): string
    {
        return "{$this->fileId} ({$this->purpose})";
    }
}

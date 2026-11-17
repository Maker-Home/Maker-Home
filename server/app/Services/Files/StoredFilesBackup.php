<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Contracts\Capabilities\StorageEntry;
use App\Contracts\Capabilities\StorageObject;
use App\Jobs\Files\RemoveKeptFile;
use App\Models\Files\StoredFile;
use App\Support\Files\FileArchiveReader;
use App\Support\Files\FileArchiveWriter;
use App\Support\Files\RecordedFile;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

/**
 * The stored files' part of a backup (docs/design.md OPS-3, OPS-30, OPS-35, SEC-17): every file a backup's
 * database records goes with it, so a restore brings back the bytes beside the rows and the keys.
 *
 * The files are those the database records in the backup's own snapshot, each read from the plugin
 * that keeps it in the form it is kept in, so a file kept encrypted stays under its own key; the stream
 * they are written to is sealed with the backups' key ({@see FileArchiveWriter}). A file its plugin does
 * not give, or gives other than its record says, is written as such and named, and the backup of the
 * files is then not whole; the database's backup is never given up for a file. A file whose record is
 * removed while backup work runs keeps its bytes until the work ends ({@see RemoveKeptFile}),
 * so a file not read is always a fault. The restore test proves that the backup holds, whole, the bytes
 * of every file its restored database records; a restore puts back at its plugin every whole file of the
 * backup the live database records, and then reads every record's file at its plugin and holds it to the
 * size and SHA-256 its record holds.
 */
final readonly class StoredFilesBackup
{
    /** The most records named in a problem. */
    private const int NAMED = 5;

    /** The most bytes read of a kept file at a time. */
    private const int PART_BYTES = 65536;

    /**
     * @param  StoredFiles  $files  Reaches the plugins that keep the files.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private StoredFiles $files,
        private LoggerInterface $log,
    ) {}

    /**
     * Every file a database records, as each record says it is kept, the oldest first. Read inside a
     * backup's snapshot, it is the files of that backup.
     *
     * @param  ConnectionInterface  $database  The database, the live one or one restored.
     * @return list<RecordedFile>
     */
    public function recordsIn(ConnectionInterface $database): array
    {
        $records = [];
        foreach ($database->table((new StoredFile)->getTable())->orderBy('id')->get(['public_id', 'purpose', 'plugin_id', 'location', 'kept_size_bytes', 'kept_sha256']) as $row) {
            $values = (array) $row;
            $records[] = new RecordedFile(
                (int) $values['plugin_id'],
                new StorageEntry((string) $values['location'], (int) $values['kept_size_bytes'], (string) $values['kept_sha256']),
                (string) $values['public_id'],
                (string) $values['purpose'],
            );
        }

        return $records;
    }

    /**
     * Write the files to a backup's stream, each read from its plugin.
     *
     * @param  list<RecordedFile>  $records  The files, as {@see recordsIn()} gives them.
     * @param  \Closure(string): void  $write  Takes the stream's bytes, in order.
     * @return array{files: int, whole: int, bytes: int, notWhole: list<RecordedFile>} How many files, how
     *                                                                                 many whole and how many
     *                                                                                 bytes; and the files not
     *                                                                                 in it whole.
     */
    public function write(array $records, \Closure $write): array
    {
        $archive = new FileArchiveWriter($write);
        $notWhole = [];
        foreach ($records as $record) {
            $opened = $this->files->openKept($record->pluginRecordId, $record->entry);
            $status = $archive->file($record->pluginRecordId, $record->entry->location, $record->entry->sizeBytes, $record->entry->sha256, $opened instanceof Refusal ? null : $opened);
            if ($status !== FileArchiveWriter::WHOLE) {
                $notWhole[] = $record;
                $this->log->warning('A stored file is not in the backup whole', ['fileId' => $record->fileId, 'pluginRecordId' => $record->pluginRecordId, 'read' => $status === FileArchiveWriter::NOT_READ ? 'not given' : 'not as recorded']);
            }
        }

        return [...$archive->finish(), 'notWhole' => $notWhole];
    }

    /**
     * Check a backup's files against the files its restored database records: the backup must hold each
     * of them whole, as its record says.
     *
     * @param  list<RecordedFile>  $records  What the restored database records.
     * @param  FileArchiveReader  $archive  The backup's files.
     * @return array{whole: int, problems: list<string>} How many it holds whole, and what does not hold, in
     *                                                   words.
     *
     * @throws \UnexpectedValueException When the stream is not of its form.
     */
    public function check(array $records, FileArchiveReader $archive): array
    {
        $recorded = [];
        foreach ($records as $record) {
            $recorded[$record->key()] = $record;
        }
        $whole = 0;
        $notWhole = [];
        $unrecorded = [];
        while (($file = $archive->next()) !== null) {
            $record = $recorded[$file->key()] ?? null;
            if ($record === null || $record->entry->sizeBytes !== $file->sizeBytes || $record->entry->sha256 !== $file->sha256) {
                $unrecorded[] = $file->location;

                continue;
            }
            unset($recorded[$file->key()]);
            if ($file->isWhole()) {
                $whole++;
            } else {
                $notWhole[] = $record->named().($file->status === FileArchiveWriter::WHOLE ? ', changed since it was created' : ($file->status === FileArchiveWriter::NOT_READ ? ', not given by its plugin when it was created' : ', not as recorded when it was created'));
            }
        }
        $problems = [];
        if ($recorded !== []) {
            $problems[] = count($recorded).' stored files the restored database records are not in the backup: '.self::first(array_map(static fn (RecordedFile $record): string => $record->named(), array_values($recorded))).'.';
        }
        if ($notWhole !== []) {
            $problems[] = count($notWhole).' stored files the restored database records are not in the backup whole: '.self::first($notWhole).'.';
        }
        if ($unrecorded !== []) {
            $problems[] = count($unrecorded).' stored files in the backup are not as the restored database records them: '.self::first($unrecorded).'.';
        }

        return ['whole' => $whole, 'problems' => $problems];
    }

    /**
     * Put back, at its plugin, every whole file of a backup that the live database records, where its
     * plugin does not already hold it whole; then read every file the live database records at its
     * plugin and hold it to the size and SHA-256 its record holds.
     *
     * @param  FileArchiveReader  $archive  The backup's files.
     * @return array{restored: int, held: int, unrecorded: int, notWhole: int, missing: list<RecordedFile>, problems: list<string>}
     *                                                                                                                              How many were put back, already held whole, not recorded now, and not in the backup whole; the
     *                                                                                                                              records whose plugin still does not hold them whole, the newest first; and what could not be
     *                                                                                                                              done, in words, one a file.
     *
     * @throws \UnexpectedValueException When the stream is not of its form.
     */
    public function restore(FileArchiveReader $archive): array
    {
        $recorded = [];
        foreach ($this->recordsIn(StoredFile::query()->getConnection()) as $record) {
            $recorded[$record->key()] = $record;
        }
        $counts = ['restored' => 0, 'held' => 0, 'unrecorded' => 0, 'notWhole' => 0];
        $problems = [];
        $proven = [];
        while (true) {
            $stream = new \SplFileObject('php://temp', 'w+b');
            $file = $archive->next(static function (string $part) use ($stream): void {
                $stream->fwrite($part);
            });
            if ($file === null) {
                break;
            }
            $record = $recorded[$file->key()] ?? null;
            if ($record === null || $record->entry->sha256 !== $file->sha256 || $record->entry->sizeBytes !== $file->sizeBytes) {
                $counts['unrecorded']++;

                continue;
            }
            if (! $file->isWhole()) {
                $counts['notWhole']++;

                continue;
            }
            if ($this->holdsWhole($record)) {
                $counts['held']++;
                $proven[$record->key()] = true;

                continue;
            }
            $put = $this->files->putKept($record->pluginRecordId, new StorageObject($file->location, $stream, $file->sizeBytes, $file->sha256));
            if ($put instanceof Refusal) {
                $problems[] = "{$record->named()}: {$put->message}";
            } elseif ($put->location !== $file->location) {
                $this->files->removeKept($record->pluginRecordId, $put);
                $problems[] = "{$record->named()}: its plugin keeps it now under another location, which its record does not name.";
            } else {
                $counts['restored']++;
            }
        }
        $missing = [];
        foreach ($recorded as $key => $record) {
            if (! isset($proven[$key]) && ! $this->holdsWhole($record)) {
                $missing[] = $record;
            }
        }

        // The newest first: a file kept since the backup was made, and so not in it, is the likeliest.
        return [...$counts, 'missing' => array_reverse($missing), 'problems' => $problems];
    }

    /**
     * Whether a file's plugin holds it as its record says, read through and held to its size and
     * SHA-256: what stands at its location after a damaged disk or a repair of its folders is not taken
     * for the file.
     *
     * @param  RecordedFile  $record  The file.
     */
    private function holdsWhole(RecordedFile $record): bool
    {
        $kept = $this->files->openKept($record->pluginRecordId, $record->entry);
        if ($kept instanceof Refusal) {
            return false;
        }
        $digest = hash_init('sha256');
        $size = 0;
        try {
            $kept->rewind();
            while (! $kept->eof()) {
                $part = $kept->fread(self::PART_BYTES);
                if ($part === false) {
                    return false;
                }
                hash_update($digest, $part);
                $size += strlen($part);
            }
        } catch (\Throwable) {
            return false;
        }

        return $size === $record->entry->sizeBytes && hash_equals($record->entry->sha256, hash_final($digest));
    }

    /**
     * The first few of a list, joined, and how many more there are.
     *
     * @param  list<string>  $named  The list.
     */
    private static function first(array $named): string
    {
        $more = count($named) - self::NAMED;

        return implode(', ', array_slice($named, 0, self::NAMED)).($more > 0 ? " and {$more} more" : '');
    }
}

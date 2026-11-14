<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Contracts\Capabilities\StorageEntry;
use App\Contracts\Capabilities\StorageObject;
use App\Models\Files\StoredFile;
use App\Support\Files\FileArchiveReader;
use App\Support\Files\FileArchiveWriter;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

/**
 * The stored files' part of a backup (docs/design.md OPS-3, OPS-30, OPS-35, SEC-17): every file a backup's
 * database records goes with it, so a restore brings back the bytes beside the rows and the keys.
 *
 * The files are those the database records in the backup's own snapshot, each read from the provider
 * that keeps it in the form it is kept in, so a file kept encrypted stays under its own key; the stream
 * they are written to is sealed with the backups' key ({@see FileArchiveWriter}). A file its provider does
 * not give, or gives other than its record says, is written as such and the backup says how many: the
 * database's backup is never given up for a file. The restore test proves that the backup holds, whole,
 * the bytes of every file its restored database records; a restore puts back at its provider every file
 * the live database records and its provider does not hold, and then says of every record whether its
 * provider holds it.
 */
final readonly class StoredFilesBackup
{
    /** The most records named in a problem. */
    private const int NAMED = 5;

    /**
     * @param  StoredFiles  $files  Reaches the providers that keep the files.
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
     * @return list<array{0: int, 1: StorageEntry}> Each file's provider record and where it keeps it.
     */
    public function recordsIn(ConnectionInterface $database): array
    {
        $records = [];
        foreach ($database->table((new StoredFile)->getTable())->orderBy('id')->get(['provider_id', 'location', 'kept_size_bytes', 'kept_sha256']) as $row) {
            $values = (array) $row;
            $records[] = [(int) $values['provider_id'], new StorageEntry((string) $values['location'], (int) $values['kept_size_bytes'], (string) $values['kept_sha256'])];
        }

        return $records;
    }

    /**
     * Write the files to a backup's stream, each read from its provider.
     *
     * @param  list<array{0: int, 1: StorageEntry}>  $records  The files, as {@see recordsIn()} gives them.
     * @param  \Closure(string): void  $write  Takes the stream's bytes, in order.
     * @return array{files: int, whole: int, bytes: int} How many files, how many whole and how many bytes.
     */
    public function write(array $records, \Closure $write): array
    {
        $archive = new FileArchiveWriter($write);
        foreach ($records as [$providerRecordId, $entry]) {
            $opened = $this->files->openKept($providerRecordId, $entry);
            $status = $archive->file($providerRecordId, $entry->location, $entry->sizeBytes, $entry->sha256, $opened instanceof Refusal ? null : self::parts($opened));
            if ($status !== FileArchiveWriter::WHOLE) {
                $this->log->warning('A stored file is not in the backup whole', ['providerRecordId' => $providerRecordId, 'location' => $entry->location, 'read' => $status === FileArchiveWriter::NOT_READ ? 'not given' : 'not as recorded']);
            }
        }
        $written = $archive->finish();
        if ($written['whole'] < $written['files']) {
            $this->log->error('Stored files are left out of a backup', ['files' => $written['files'], 'leftOut' => $written['files'] - $written['whole']]);
        }

        return $written;
    }

    /**
     * Check a backup's files against the files its restored database records: the backup must hold each
     * of them, and those it read whole must be whole now.
     *
     * @param  list<array{0: int, 1: StorageEntry}>  $records  What the restored database records.
     * @param  FileArchiveReader  $archive  The backup's files.
     * @return array{whole: int, notRead: int, problems: list<string>} How many it holds whole, how many it
     *                                                                 said it could not read when made, and
     *                                                                 what does not hold, in words.
     *
     * @throws \UnexpectedValueException When the stream is not of its form.
     */
    public function check(array $records, FileArchiveReader $archive): array
    {
        $recorded = [];
        foreach ($records as [$providerRecordId, $entry]) {
            $recorded[$providerRecordId.'/'.$entry->location] = $entry;
        }
        $whole = 0;
        $notRead = 0;
        $damaged = [];
        $unrecorded = [];
        while (($file = $archive->next()) !== null) {
            $entry = $recorded[$file->key()] ?? null;
            unset($recorded[$file->key()]);
            if ($entry === null || $entry->sizeBytes !== $file->sizeBytes || $entry->sha256 !== $file->sha256) {
                $unrecorded[] = $file->location;
            } elseif ($file->isWhole()) {
                $whole++;
            } elseif ($file->status === FileArchiveWriter::WHOLE) {
                $damaged[] = $file->location;
            } else {
                $notRead++;
            }
        }
        $problems = [];
        if ($recorded !== []) {
            $problems[] = count($recorded).' stored files the restored database records are not in the backup: '.implode(', ', array_slice(array_map(static fn (StorageEntry $entry): string => $entry->location, array_values($recorded)), 0, self::NAMED)).'.';
        }
        if ($damaged !== []) {
            $problems[] = count($damaged).' stored files in the backup are not as they were when it was made: '.implode(', ', array_slice($damaged, 0, self::NAMED)).'.';
        }
        if ($unrecorded !== []) {
            $problems[] = count($unrecorded).' stored files in the backup are not as the restored database records them: '.implode(', ', array_slice($unrecorded, 0, self::NAMED)).'.';
        }

        return ['whole' => $whole, 'notRead' => $notRead, 'problems' => $problems];
    }

    /**
     * Put back, at its provider, every file of a backup that the live database records and its provider
     * no longer holds; then ask of every file the live database records whether its provider holds it.
     *
     * @param  FileArchiveReader  $archive  The backup's files.
     * @return array{restored: int, held: int, unrecorded: int, notRead: int, missing: list<string>, problems: list<string>}
     *                                                                                                                       How many were put back, already held, not recorded now, and not read when the backup was made; the
     *                                                                                                                       records whose provider still does not hold them, the newest first; and what could not be done, in words.
     *
     * @throws \UnexpectedValueException When the stream is not of its form.
     */
    public function restore(FileArchiveReader $archive): array
    {
        $recorded = [];
        foreach ($this->recordsIn(StoredFile::query()->getConnection()) as [$providerRecordId, $entry]) {
            $recorded[$providerRecordId.'/'.$entry->location] = [$providerRecordId, $entry];
        }
        $counts = ['restored' => 0, 'held' => 0, 'unrecorded' => 0, 'notRead' => 0];
        $problems = [];
        while (true) {
            $stream = new \SplFileObject('php://temp', 'w+b');
            $file = $archive->next(static function (string $part) use ($stream): void {
                $stream->fwrite($part);
            });
            if ($file === null) {
                break;
            }
            $record = $recorded[$file->key()] ?? null;
            if ($record === null || $record[1]->sha256 !== $file->sha256 || $record[1]->sizeBytes !== $file->sizeBytes) {
                $counts['unrecorded']++;

                continue;
            }
            if (! $file->isWhole()) {
                $counts['notRead']++;

                continue;
            }
            $holds = $this->files->holdsKept($file->providerRecordId, $record[1]);
            if ($holds === true) {
                $counts['held']++;

                continue;
            }
            $put = $holds instanceof Refusal ? $holds : $this->files->putKept($file->providerRecordId, new StorageObject($file->location, $stream, $file->sizeBytes, $file->sha256));
            if ($put instanceof Refusal) {
                $problems[] = "{$file->location}: {$put->message}";
            } elseif ($put->location !== $file->location) {
                $this->files->removeKept($file->providerRecordId, $put);
                $problems[] = "{$file->location}: its provider keeps it now under another location, which its record does not name.";
            } else {
                $counts['restored']++;
            }
        }
        $missing = [];
        foreach ($recorded as [$providerRecordId, $entry]) {
            if ($this->files->holdsKept($providerRecordId, $entry) !== true) {
                $missing[] = $entry->location;
            }
        }

        // The newest first: a file kept since the backup was made, and so not in it, is the likeliest.
        return [...$counts, 'missing' => array_reverse($missing), 'problems' => array_slice($problems, 0, self::NAMED)];
    }

    /**
     * A kept object's bytes, a part at a time, from its start.
     *
     * @param  \SplFileObject  $kept  What the provider gave.
     * @return \Generator<int, string>
     *
     * @throws \RuntimeException When it cannot be read.
     */
    private static function parts(\SplFileObject $kept): \Generator
    {
        $kept->rewind();
        while (! $kept->eof()) {
            $part = $kept->fread(65536);
            if ($part === false) {
                throw new \RuntimeException('The stored file could not be read.');
            }
            yield $part;
        }
    }
}

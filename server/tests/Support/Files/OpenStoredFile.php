<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Contracts\People\PersonRepository;
use App\Jobs\JobQueue\QueuedJob;
use App\Services\Files\StoredFiles;
use App\Support\Files\OpenedFile;

/**
 * A job that opens a person's stored file and notes what it read, as later work on a file an operation
 * took will (a report reading an upload, a message carrying a picture): pushed in the operation's
 * transaction and run by a worker after it commits.
 */
final class OpenStoredFile extends QueuedJob
{
    /**
     * @param  string  $purpose  What the file is for.
     * @param  string  $personId  Whose it is.
     * @param  string  $fileId  The file.
     */
    public function __construct(
        public readonly string $purpose,
        public readonly string $personId,
        public readonly string $fileId,
    ) {}

    /**
     * Open it and note what it holds, or the code it was refused with.
     *
     * @param  StoredFiles  $files  The stored files.
     * @param  PersonRepository  $people  Finds the person.
     * @param  OpenedFiles  $opened  Where it notes it.
     *
     * @throws \LogicException When the person is not on file.
     */
    public function handle(StoredFiles $files, PersonRepository $people, OpenedFiles $opened): void
    {
        $person = $people->find($this->personId) ?? throw new \LogicException('The person is not on file.');
        $file = $files->open($this->purpose, $person, $this->fileId);
        $opened->read[$this->fileId] = $file instanceof OpenedFile ? $file->contents() : 'refused: '.$file->code->value;
    }
}

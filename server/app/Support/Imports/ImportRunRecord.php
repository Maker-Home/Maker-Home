<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Enums\Imports\ImportRunState;
use App\Enums\Imports\ImportRunType;
use App\Services\Imports\ImportRuns;
use App\Support\PublicId;

/**
 * One run of an import as its working row holds it (docs/design.md MIG-3, MIG-6, MIG-29, R88): which source it
 * read, whether it was a dry run, its type and, for an incremental run, the moment it read changes since, the one person it brought up to date where it was a refresh, who
 * started it, where it is, what it did with the records it read, why it failed where it did, and when it
 * was made, started and ended. Read and written only through {@see ImportRuns}.
 */
final readonly class ImportRunRecord
{
    /**
     * @param  int  $id  The row's key, which never leaves the server.
     * @param  PublicId  $publicId  The run's id.
     * @param  int  $pluginId  The import source's plugin record.
     * @param  ?int  $personId  The row key of the one person it brings up to date; null for a whole run.
     * @param  ?string  $startedByPerson  The public id of who started it; null for a run on a schedule.
     * @param  bool  $dryRun  Whether it writes nothing.
     * @param  ImportRunState  $state  Where it is.
     * @param  int  $madeCount  Records it made.
     * @param  int  $changedCount  Records it changed.
     * @param  int  $unchangedCount  Records it found as they were.
     * @param  int  $unplacedCount  Records it could not place.
     * @param  int  $refusedCount  Records it was refused writing.
     * @param  int  $possibleDuplicateCount  People it made who look like someone on record.
     * @param  ?string  $failure  Why it failed, for an admin, naming no person; null unless it failed.
     * @param  \DateTimeImmutable  $createdAt  When it was started.
     * @param  ?\DateTimeImmutable  $startedAt  When it began running; null while it waits.
     * @param  ?\DateTimeImmutable  $finishedAt  When it ended; null until it does.
     * @param  ?int  $startedByIntegrationKey  The row key of the integration key that started it, where a key called alone; null otherwise.
     * @param  ImportRunType  $type  Whether it reads the whole source or what changed since a moment.
     * @param  ?\DateTimeImmutable  $changedSince  The moment an incremental run reads changes since; null for a full run.
     */
    public function __construct(
        public int $id,
        public PublicId $publicId,
        public int $pluginId,
        public ?int $personId,
        public ?string $startedByPerson,
        public bool $dryRun,
        public ImportRunState $state,
        public int $madeCount,
        public int $changedCount,
        public int $unchangedCount,
        public int $unplacedCount,
        public int $refusedCount,
        public int $possibleDuplicateCount,
        public ?string $failure,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $startedAt,
        public ?\DateTimeImmutable $finishedAt,
        public ?int $startedByIntegrationKey = null,
        public ImportRunType $type = ImportRunType::Full,
        public ?\DateTimeImmutable $changedSince = null,
    ) {}

    /**
     * Whether it is a run on a schedule, which nobody started: neither a person nor a key.
     */
    public function unattended(): bool
    {
        return $this->startedByPerson === null && $this->startedByIntegrationKey === null;
    }

    /**
     * Whether it is an incremental run, which reads what changed since a moment and never the whole source.
     */
    public function incremental(): bool
    {
        return $this->type === ImportRunType::Incremental;
    }
}

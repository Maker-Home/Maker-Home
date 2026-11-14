<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Enums\Backups\BackupOutcome;
use App\Enums\Backups\BackupRunKind;
use App\Enums\Integrations\BackupKind;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Backups\BackupRunRecord;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * The record of the backups and the restore tests (docs/design.md OPS-36), the working table
 * `backup_runs`, written here and nowhere else. A row is written once, when its run has ended, and
 * never changed: a backup that is later removed from the destination keeps its row, which says what was
 * made.
 */
final readonly class BackupRuns
{
    /**
     * @param  WorkingStore  $store  The one way to write a working table.
     */
    public function __construct(private WorkingStore $store) {}

    /**
     * Record a run that has ended.
     *
     * @param  BackupRunRecord  $run  The run.
     * @param  ?string  $connection  The database to write it into, by its connection's name; the live
     *                               one when null.
     *
     * @throws \JsonException When the table counts cannot be written as JSON.
     */
    public function record(BackupRunRecord $run, ?string $connection = null): void
    {
        $row = self::rowOf($run);
        $this->store->write(WorkingTable::BackupRuns, static fn (Builder $table): bool => $table->insert($row), $connection);
    }

    /**
     * Record rows that stand or fall together, in one insert: both are written or neither is.
     *
     * @param  non-empty-list<BackupRunRecord>  $runs  The rows.
     *
     * @throws \JsonException When the table counts cannot be written as JSON.
     */
    public function recordTogether(array $runs): void
    {
        $rows = array_map(self::rowOf(...), $runs);
        $this->store->write(WorkingTable::BackupRuns, static fn (Builder $table): bool => $table->insert($rows));
    }

    /**
     * Whether this database knows a backup run: it made the run, or it was restored from a backup the
     * run made ({@see BackupRestorer::restore()} writes that restore's row into it under the run's
     * batch). A database that knows neither does not hold the run's records.
     *
     * @param  string  $batch  The run.
     */
    public function knows(string $batch): bool
    {
        return $this->store->table(WorkingTable::BackupRuns)->where('batch', $batch)->exists();
    }

    /**
     * The newest backup of a kind that succeeded.
     *
     * @param  BackupKind  $contents  What it holds.
     * @param  ?string  $destination  Only one sent to this destination; any when null.
     */
    public function lastGood(BackupKind $contents, ?string $destination = null): ?BackupRunRecord
    {
        $query = $this->rows()->where('kind', BackupRunKind::Backup->value)->where('contents', $contents->value)->where('outcome', BackupOutcome::Succeeded->value);

        return $this->first($destination === null ? $query : $query->where('destination', $destination));
    }

    /**
     * The newest restore test, however it ended.
     */
    public function lastRestoreTest(): ?BackupRunRecord
    {
        return $this->first($this->rows()->where('kind', BackupRunKind::RestoreTest->value));
    }

    /**
     * The backup that succeeded under a name and was sent to a destination.
     *
     * @param  string  $name  The backup's name.
     * @param  string  $destination  The destination's name.
     */
    public function backupNamed(string $name, string $destination): ?BackupRunRecord
    {
        return $this->first($this->rows()->where('kind', BackupRunKind::Backup->value)->where('outcome', BackupOutcome::Succeeded->value)->where('name', $name)->where('destination', $destination));
    }

    /**
     * The file of a kind a backup run stored and kept at the destination: one that succeeded, or a backup
     * of the stored files that is not whole and was kept for the files it holds.
     *
     * @param  string  $batch  The run.
     * @param  BackupKind  $contents  What the file holds.
     */
    public function backupInBatch(string $batch, BackupKind $contents): ?BackupRunRecord
    {
        return $this->first($this->rows()->where('kind', BackupRunKind::Backup->value)->where('batch', $batch)->where('contents', $contents->value)->whereNotNull('name')->whereNotNull('location'));
    }

    /**
     * A run as its row's columns.
     *
     * @param  BackupRunRecord  $run  The run.
     * @return array<string, mixed>
     *
     * @throws \JsonException When the table counts cannot be written as JSON.
     */
    private static function rowOf(BackupRunRecord $run): array
    {
        return [
            'batch' => $run->batch,
            'kind' => $run->kind->value,
            'contents' => $run->contents->value,
            'outcome' => $run->outcome->value,
            'name' => $run->name,
            'size_bytes' => $run->sizeBytes,
            'sha256' => $run->sha256,
            'destination' => $run->destination,
            'location' => $run->location,
            'stored_at' => $run->storedAt?->format('Y-m-d H:i:s.uP'),
            'table_rows' => $run->tableRows === null ? null : json_encode($run->tableRows, JSON_THROW_ON_ERROR),
            'audit_last_sequence' => $run->auditLastSequence,
            'audit_last_fingerprint' => $run->auditLastFingerprint,
            'for_person_id' => $run->forPersonId,
            'detail' => $run->detail,
            'started_at' => $run->startedAt->format('Y-m-d H:i:s.uP'),
            'finished_at' => $run->finishedAt->format('Y-m-d H:i:s.uP'),
        ];
    }

    /**
     * Every row, the newest first.
     */
    private function rows(): Builder
    {
        return $this->store->table(WorkingTable::BackupRuns)->orderByDesc('finished_at')->orderByDesc('id');
    }

    /**
     * The first row a query finds.
     *
     * @param  Builder  $query  The query.
     */
    private function first(Builder $query): ?BackupRunRecord
    {
        $row = $query->first();

        return $row === null ? null : $this->recordOf($row);
    }

    /**
     * A row as read.
     *
     * @param  object  $row  The row's columns.
     *
     * @throws \JsonException When the stored table counts are not JSON.
     */
    private function recordOf(object $row): BackupRunRecord
    {
        /** @var object{id: int|string, batch: string, kind: string, contents: string, outcome: string, name: ?string, size_bytes: int|string|null, sha256: ?string, destination: ?string, location: ?string, stored_at: ?string, table_rows: ?string, audit_last_sequence: int|string|null, audit_last_fingerprint: ?string, for_person_id: ?string, detail: ?string, started_at: string, finished_at: string} $row */
        $tableRows = null;
        if ($row->table_rows !== null) {
            $tableRows = [];
            $decoded = json_decode($row->table_rows, true, 4, JSON_THROW_ON_ERROR);
            foreach (is_array($decoded) ? $decoded : [] as $table => $count) {
                $tableRows[(string) $table] = is_int($count) ? $count : 0;
            }
        }

        return new BackupRunRecord(
            batch: $row->batch,
            kind: BackupRunKind::from($row->kind),
            contents: BackupKind::from($row->contents),
            outcome: BackupOutcome::from($row->outcome),
            startedAt: CarbonImmutable::parse($row->started_at)->utc()->toDateTimeImmutable(),
            finishedAt: CarbonImmutable::parse($row->finished_at)->utc()->toDateTimeImmutable(),
            name: $row->name,
            sizeBytes: $row->size_bytes === null ? null : (int) $row->size_bytes,
            sha256: $row->sha256,
            destination: $row->destination,
            location: $row->location,
            storedAt: $row->stored_at === null ? null : CarbonImmutable::parse($row->stored_at)->utc()->toDateTimeImmutable(),
            tableRows: $tableRows,
            auditLastSequence: $row->audit_last_sequence === null ? null : (int) $row->audit_last_sequence,
            auditLastFingerprint: $row->audit_last_fingerprint,
            forPersonId: $row->for_person_id,
            detail: $row->detail,
            id: (int) $row->id,
        );
    }
}

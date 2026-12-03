<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\PublicIdGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;

/**
 * The claims that a step of a sequence was sent (docs/design.md NTF-4, D154): the working table
 * `notification_step_sends`, one row for each step of one sequence about one record, and the one writer
 * and reader of it.
 *
 * A sequence's start is the row of its first step. A run claims a row before it sends the step, and the
 * claim lapses after a while, so a run that died is taken over by a later one; the notifier sends
 * nothing twice for one step's origin, so a step taken over is sent to nobody twice. A step sent is
 * marked so, in the transaction that writes the row of the next step; a step whose reason no longer
 * holds is marked stopped, and no row follows it. The unique key on the sequence, the record and the
 * step makes each step one row, so a sequence started twice for one record is one sequence. A sequence
 * anchored to a day of its record keeps that anchor on each of its rows, as it keeps its start.
 */
final readonly class SequenceStepSends
{
    /** How long a claim stands before a later run may take the step over. */
    public const int CLAIM_SECONDS = 900;

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /**
     * @param  WorkingStore  $store  Writes and reads the table.
     * @param  ConnectionResolverInterface  $connections  The transaction a sent step and its next are written in. Its default connection is asked at each call.
     * @param  PublicIdGenerator  $ids  The origin of each step, which its messages are sent for.
     */
    public function __construct(
        private WorkingStore $store,
        private ConnectionResolverInterface $connections,
        private PublicIdGenerator $ids,
    ) {}

    /**
     * Write the first step of a sequence about one record, unless it was started for it already.
     *
     * @param  string  $sequenceKey  The sequence.
     * @param  string  $subjectId  The public id of the record it is about.
     * @param  \DateTimeInterface  $startedAt  When it starts.
     * @param  ?\DateTimeInterface  $anchorAt  The anchor of a sequence anchored to a day of its record; null for one that is not.
     * @return bool Whether it was started now.
     */
    public function start(string $sequenceKey, string $subjectId, \DateTimeInterface $startedAt, ?\DateTimeInterface $anchorAt = null): bool
    {
        return $this->store->statement(
            WorkingTable::NotificationStepSends,
            'INSERT INTO notification_step_sends (public_id, sequence_key, subject_id, step, started_at, anchor_at) VALUES (?, ?, ?, 0, ?::timestamptz, ?::timestamptz) '
            .'ON CONFLICT (sequence_key, subject_id, step) DO NOTHING',
            [$this->ids->next()->value, $sequenceKey, $subjectId, self::moment($startedAt), $anchorAt === null ? null : self::moment($anchorAt)],
        ) === 1;
    }

    /**
     * One batch of the steps waiting to be sent, whose claim, where they have one, has lapsed, in the
     * order they were written: a step not yet due is answered too, since when it is due is the setting's.
     * None while the table's migration is pending, so no step waits until it is applied; inside a
     * transaction the read runs under a savepoint, so a missing table leaves the transaction usable.
     *
     * @param  \DateTimeInterface  $now  The moment now.
     * @param  int  $afterRowKey  The row key the batch before ended at; 0 for the first.
     * @param  int  $most  The most to answer.
     * @return list<array{id: int, publicId: string, sequenceKey: string, subjectId: string, step: int, startedAt: CarbonImmutable, anchorAt: ?CarbonImmutable}>
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    public function waiting(\DateTimeInterface $now, int $afterRowKey, int $most): array
    {
        $read = fn (): Collection => $this->waitingQuery($now)->where('id', '>', $afterRowKey)->orderBy('id')->limit($most)
            ->get(['id', 'public_id', 'sequence_key', 'subject_id', 'step', 'started_at', 'anchor_at']);
        try {
            $rows = $this->connections->connection()->transactionLevel() > 0 ? $this->connections->connection()->transaction($read) : $read();
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_TABLE) {
                return [];
            }
            throw $exception;
        }
        $waiting = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $waiting[] = [
                'id' => (int) $row['id'],
                'publicId' => (string) $row['public_id'],
                'sequenceKey' => (string) $row['sequence_key'],
                'subjectId' => (string) $row['subject_id'],
                'step' => (int) $row['step'],
                'startedAt' => CarbonImmutable::parse((string) $row['started_at'])->utc(),
                'anchorAt' => is_string($row['anchor_at']) ? CarbonImmutable::parse($row['anchor_at'])->utc() : null,
            ];
        }

        return $waiting;
    }

    /**
     * The steps still to be sent of some sequences about some records, claimed or not, read for them all in
     * one statement: each with its sequence, its record, its number and when its sequence started.
     *
     * @param  list<string>  $sequenceKeys  The sequences.
     * @param  list<string>  $subjectIds  The public ids of the records.
     * @return list<array{sequenceKey: string, subjectId: string, step: int, startedAt: CarbonImmutable, anchorAt: ?CarbonImmutable}>
     */
    public function unsentOf(array $sequenceKeys, array $subjectIds): array
    {
        if ($sequenceKeys === [] || $subjectIds === []) {
            return [];
        }
        $unsent = [];
        foreach ($this->store->table(WorkingTable::NotificationStepSends)->whereIn('sequence_key', array_values(array_unique($sequenceKeys)))->whereIn('subject_id', array_values(array_unique($subjectIds)))
            ->whereNull('sent_at')->whereNull('stopped_at')->orderBy('id')->get(['sequence_key', 'subject_id', 'step', 'started_at', 'anchor_at']) as $row) {
            $row = (array) $row;
            $unsent[] = [
                'sequenceKey' => (string) $row['sequence_key'],
                'subjectId' => (string) $row['subject_id'],
                'step' => (int) $row['step'],
                'startedAt' => CarbonImmutable::parse((string) $row['started_at'])->utc(),
                'anchorAt' => is_string($row['anchor_at']) ? CarbonImmutable::parse($row['anchor_at'])->utc() : null,
            ];
        }

        return $unsent;
    }

    /**
     * Claim a waiting step for this run.
     *
     * @param  int  $rowKey  The step's row key.
     * @param  \DateTimeInterface  $now  The moment now.
     * @return bool Whether this run holds it now: false when another run claimed it, or it was sent or stopped.
     */
    public function claim(int $rowKey, \DateTimeInterface $now): bool
    {
        return $this->store->statement(
            WorkingTable::NotificationStepSends,
            'UPDATE notification_step_sends SET claimed_at = ?::timestamptz WHERE id = ? AND sent_at IS NULL AND stopped_at IS NULL '
            .'AND (claimed_at IS NULL OR claimed_at <= ?::timestamptz)',
            [self::moment($now), $rowKey, self::moment(self::lapsedBefore($now))],
        ) === 1;
    }

    /**
     * Let go of a claimed step, so the next run sends it: a message of it could not be handed over now.
     *
     * @param  int  $rowKey  The step's row key.
     */
    public function release(int $rowKey): void
    {
        $this->store->statement(WorkingTable::NotificationStepSends, 'UPDATE notification_step_sends SET claimed_at = NULL WHERE id = ? AND sent_at IS NULL', [$rowKey]);
    }

    /**
     * Mark a claimed step sent, and write its next step where the sequence has one, in one transaction.
     *
     * @param  array{sequenceKey: string, subjectId: string, step: int, startedAt: CarbonImmutable, anchorAt: ?CarbonImmutable}  $row  The step.
     * @param  int  $rowKey  Its row key.
     * @param  \DateTimeInterface  $now  The moment now.
     * @param  bool  $next  Whether a step follows it.
     */
    public function sent(array $row, int $rowKey, \DateTimeInterface $now, bool $next): void
    {
        $this->connections->connection()->transaction(function () use ($row, $rowKey, $now, $next): void {
            $this->store->statement(WorkingTable::NotificationStepSends, 'UPDATE notification_step_sends SET sent_at = ?::timestamptz WHERE id = ?', [self::moment($now), $rowKey]);
            if ($next) {
                $this->store->statement(
                    WorkingTable::NotificationStepSends,
                    'INSERT INTO notification_step_sends (public_id, sequence_key, subject_id, step, started_at, anchor_at) VALUES (?, ?, ?, ?, ?::timestamptz, ?::timestamptz) '
                    .'ON CONFLICT (sequence_key, subject_id, step) DO NOTHING',
                    [$this->ids->next()->value, $row['sequenceKey'], $row['subjectId'], $row['step'] + 1, self::moment($row['startedAt']), $row['anchorAt'] === null ? null : self::moment($row['anchorAt'])],
                );
            }
        });
    }

    /**
     * Mark a step stopped: its reason no longer holds, and no later step is sent.
     *
     * @param  int  $rowKey  The step's row key.
     * @param  \DateTimeInterface  $now  The moment now.
     */
    public function stopped(int $rowKey, \DateTimeInterface $now): void
    {
        $this->store->statement(WorkingTable::NotificationStepSends, 'UPDATE notification_step_sends SET stopped_at = ?::timestamptz WHERE id = ?', [self::moment($now), $rowKey]);
    }

    /**
     * Each step of a sequence about one record written so far, in their order, with what became of it:
     * `waiting`, `sent` or `stopped`.
     *
     * @param  string  $sequenceKey  The sequence.
     * @param  string  $subjectId  The public id of the record.
     * @return list<string>
     */
    public function statesOf(string $sequenceKey, string $subjectId): array
    {
        $states = [];
        foreach ($this->store->table(WorkingTable::NotificationStepSends)->where('sequence_key', $sequenceKey)->where('subject_id', $subjectId)->orderBy('step')->get(['sent_at', 'stopped_at']) as $row) {
            $row = (array) $row;
            $states[] = $row['stopped_at'] !== null ? 'stopped' : ($row['sent_at'] !== null ? 'sent' : 'waiting');
        }

        return $states;
    }

    /**
     * The steps waiting, whose claim has lapsed or who have none.
     *
     * @param  \DateTimeInterface  $now  The moment now.
     */
    private function waitingQuery(\DateTimeInterface $now): Builder
    {
        $lapsed = self::moment(self::lapsedBefore($now));

        return $this->store->table(WorkingTable::NotificationStepSends)
            ->whereNull('sent_at')->whereNull('stopped_at')
            ->where(static fn (Builder $claim): Builder => $claim->whereNull('claimed_at')->orWhere('claimed_at', '<=', $lapsed));
    }

    /**
     * The moment before which a claim has lapsed.
     *
     * @param  \DateTimeInterface  $now  The moment now.
     */
    private static function lapsedBefore(\DateTimeInterface $now): CarbonImmutable
    {
        return CarbonImmutable::instance($now)->subSeconds(self::CLAIM_SECONDS);
    }

    /**
     * A moment as the database is given it.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    private static function moment(\DateTimeInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->utc()->format(self::MOMENT_FORMAT);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Enums\AuditAction;
use App\Enums\AuditClass;
use App\Enums\AuditEntryType;
use App\Support\Audit\AuditPathViolation;
use App\Support\Audit\ChangedRecord;
use App\Support\Audit\PendingChange;
use App\Support\Audit\PendingEntry;
use App\Support\Audit\RecordServices;
use App\Support\RequestIds;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\PostgresConnection;

/**
 * Laravel's PostgreSQL connection with the audit path built in: every connection the application makes
 * is one of these (the audit service provider registers it as the `pgsql` driver's connection).
 *
 * Two things are added. Every statement's text goes to the connection's {@see WriteGuard} before it is
 * sent, through Laravel's `beforeExecuting` hook, which every query method passes through; a read costs
 * one anchored match and one search of its text. And the audit entries of the open transaction are held
 * here, each with the transaction level it was made at: when a savepoint is rolled back the entries made
 * inside it are dropped, when a savepoint is released its entries join the level around it, and a new
 * outermost transaction starts with none. As the outermost transaction is about to commit, Laravel's own
 * `committing` step runs, which both `transaction()` and `commit()` take, so a commit cannot skip it:
 * its listeners run first, so a record one of them saves is held too; then the records the held entries
 * are about, with those written with no entry (a write of excluded columns alone), are handed to the
 * listeners of changed records ({@see ChangedRecordsDispatcher}), each under a
 * savepoint of its own; and then the held entries are written to the trail inside the transaction
 * ({@see AuditChainWriter}), each carrying the one id made for that commit, so every entry the outermost
 * transaction commits shares it, those of the savepoints released inside it included. Nothing runs
 * between that write and the commit itself.
 *
 * One record is one entry per transaction where it is made: an entry of a record updated whose newest
 * held entry is the same record's creation, at the same level and by the same actor, is folded into
 * that one, each field the update holds taking the place of the field's value after in the creation, or
 * added to it, so the record is recorded once, as created with the values that committed, at the moment
 * it was created. At another level, as inside a savepoint that may yet be rolled back, or by another
 * actor, the two stay two, and once another entry of the record is held after its creation, as a
 * released savepoint's update is, every later update stays its own entry. A removal is never folded.
 *
 * A record write whose statement was sent but whose entry was never held (the save failed after its
 * statement, or something else used the statement's opening) marks its level, and a mark is dropped with
 * a rolled-back savepoint like an entry. A mark still standing at commit fails the commit.
 *
 * When a committing listener fails, the entries cannot be written, or a mark stands, the whole
 * transaction is rolled back through Laravel's own rollback, which also sets its count of open
 * transactions back to none, before the failure is thrown: so a change never commits without its
 * entries, no transaction is left open on the session, and the next save on the connection is refused
 * for want of a transaction rather than sent on its own.
 */
final class AuditedConnection extends PostgresConnection
{
    /** @var list<array{level: int, entry: PendingEntry}> The open transaction's entries, oldest first. */
    private array $pendingEntries = [];

    /** @var array<string, int> The position in the held entries of the newest held entry of each record, by its type and public id. */
    private array $newestHeld = [];

    /** @var list<array{level: int, record: ChangedRecord}> The records written with no entry, as a touch writes, oldest first. */
    private array $changedWithoutEntry = [];

    /** @var list<int> The level of each record write that was sent and holds no entry. */
    private array $unrecordedWrites = [];

    private ?RecordServices $services = null;

    /**
     * @param  \PDO|Closure  $pdo  The PDO connection, or what makes it.
     * @param  string  $database  The database's name.
     * @param  string  $tablePrefix  The table prefix; always empty here.
     * @param  array<string, mixed>  $config  The connection's configuration.
     * @param  WriteGuard  $guard  This connection's write guard.
     * @param  Closure(): RecordServices  $makeServices  Makes the record services at first use, so the
     *                                                   container is not asked while the connection is made.
     */
    public function __construct(
        \PDO|Closure $pdo,
        string $database,
        string $tablePrefix,
        array $config,
        private readonly WriteGuard $guard,
        private readonly Closure $makeServices,
    ) {
        parent::__construct($pdo, $database, $tablePrefix, $config);
        $this->beforeExecuting(function (string $query): void {
            $this->guard->check($query);
        });
    }

    /**
     * This connection's write guard.
     */
    public function writeGuard(): WriteGuard
    {
        return $this->guard;
    }

    /**
     * What record models saved on this connection use.
     */
    public function recordServices(): RecordServices
    {
        return $this->services ??= ($this->makeServices)();
    }

    /**
     * Hold an entry until the transaction it was made in commits: an update of a record whose newest held
     * entry is its creation, held at this level by the same actor, is folded into the creation instead
     * (see the class). The newest held entry is found through an index, so holding costs the same however
     * many entries the transaction holds.
     *
     * @param  PendingEntry  $entry  The entry.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function holdAuditEntry(PendingEntry $entry): void
    {
        $level = $this->transactionLevel();
        if ($level === 0) {
            throw new \LogicException('An audit entry is held only inside a transaction.');
        }
        $key = self::recordKey($entry);
        $newest = $this->newestHeld[$key] ?? null;
        if ($newest !== null && $entry->type === AuditEntryType::Change && $entry->action === AuditAction::Updated) {
            $held = $this->pendingEntries[$newest];
            $created = $held['entry'];
            if ($held['level'] === $level
                && $created->type === AuditEntryType::Change
                && $created->action === AuditAction::Created
                && get_object_vars($created->actor) === get_object_vars($entry->actor)) {
                $this->pendingEntries[$newest]['entry'] = self::folded($created, $entry);

                return;
            }
        }
        $this->pendingEntries[] = ['level' => $level, 'entry' => $entry];
        $this->newestHeld[$key] = array_key_last($this->pendingEntries);
    }

    /**
     * The key a held entry's record is found by in the index of the newest held entry of each record.
     *
     * @param  PendingEntry  $entry  The entry.
     */
    private static function recordKey(PendingEntry $entry): string
    {
        return $entry->recordType."\0".$entry->recordPublicId;
    }

    /**
     * Build the index of the newest held entry of each record again, after held entries were dropped.
     */
    private function indexHeldEntries(): void
    {
        $this->newestHeld = [];
        foreach ($this->pendingEntries as $index => $held) {
            $this->newestHeld[self::recordKey($held['entry'])] = $index;
        }
    }

    /**
     * A creation with a later update of the same record folded into it: each field of the update takes
     * the place of that field's value after, or is added, as a field the record was made with; the
     * creation's moment stands. A secret field set to nothing is left out, as a creation leaves it.
     *
     * @param  PendingEntry  $created  The held entry of the record's creation.
     * @param  PendingEntry  $updated  The entry of its update.
     */
    private static function folded(PendingEntry $created, PendingEntry $updated): PendingEntry
    {
        $changes = [];
        foreach ($created->changes as $change) {
            $changes[$change->field] = $change;
        }
        foreach ($updated->changes as $change) {
            if ($change->auditClass === AuditClass::Secret && $change->after === null) {
                unset($changes[$change->field]);

                continue;
            }
            $changes[$change->field] = new PendingChange($change->field, $change->auditClass, false, null, true, $change->after);
        }

        return new PendingEntry(
            $created->type,
            $created->action,
            $created->actor,
            $created->at,
            $created->recordType,
            $created->recordPublicId,
            $created->recordTable,
            array_values($changes),
        );
    }

    /**
     * Hold a record that a write changed with no entry, as a write of its excluded columns alone does,
     * until the transaction commits: it is handed to the listeners of changed records with those the
     * entries name, and is dropped with a rolled-back savepoint like an entry.
     *
     * @param  ChangedRecord  $record  The record.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function holdChangedRecord(ChangedRecord $record): void
    {
        if ($this->transactionLevel() === 0) {
            throw new \LogicException('A changed record is held only inside a transaction.');
        }
        $this->changedWithoutEntry[] = ['level' => $this->transactionLevel(), 'record' => $record];
    }

    /**
     * Mark that a record write was sent at this level and holds no entry, so this level cannot commit.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function markUnrecordedWrite(): void
    {
        if ($this->transactionLevel() === 0) {
            throw new \LogicException('A record write is marked only inside a transaction.');
        }
        $this->unrecordedWrites[] = $this->transactionLevel();
    }

    /**
     * How many entries the open transaction holds.
     */
    public function heldAuditEntryCount(): int
    {
        return count($this->pendingEntries);
    }

    /**
     * The entries the open transaction holds, oldest first: a read, for a test of what a write that is
     * then rolled back would have put on the trail, such as a migration's.
     *
     * @return list<PendingEntry>
     */
    public function heldAuditEntries(): array
    {
        return array_column($this->pendingEntries, 'entry');
    }

    /**
     * Run some work with reconnecting switched off: a statement that finds the session lost fails, where
     * Laravel would otherwise open a new session and send it again. For work that holds something that
     * lives in the session, such as a session lock.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work  The work.
     * @return TResult What it returned.
     */
    public function withoutReconnecting(Closure $work): mixed
    {
        $reconnector = $this->reconnector;
        $this->reconnector = static function (Connection $lost): never {
            throw new LostConnectionException('The database session was lost while something held in it was needed, so no new session is opened.');
        };
        try {
            return $work();
        } finally {
            $this->reconnector = $reconnector;
        }
    }

    /**
     * Laravel's transaction steps, with the trail's work at each: before the outermost commit, run its
     * listeners and then write the entries; move a released savepoint's entries and marks out a level;
     * start a new transaction with none.
     *
     * @param  string  $event  The step's name: `beganTransaction`, `committing`, `committed` or `rollingBack`.
     * @return mixed What the event dispatcher returned.
     *
     * @throws \Throwable When a committing listener failed, the entries could not be written or a mark
     *                    stands; the transaction is rolled back first.
     */
    #[\Override]
    protected function fireConnectionEvent(mixed $event): mixed
    {
        if ($event === 'committing') {
            try {
                $dispatched = parent::fireConnectionEvent($event);
            } catch (\Throwable $failure) {
                // Laravel counts the transaction closed and leaves it open on the session.
                $this->rollBackWhole();

                throw $failure;
            }
            if (($this->pendingEntries !== [] || $this->changedWithoutEntry !== []) && $this->unrecordedWrites === []) {
                try {
                    $this->recordServices()->changedRecords->hand($this, array_column($this->pendingEntries, 'entry'), array_column($this->changedWithoutEntry, 'record'));
                } catch (\Throwable $failure) {
                    // A listener's own failure is caught where it runs; this is the database's.
                    $this->rollBackWhole();

                    throw $failure;
                }
            }
            $this->writeHeldEntries();

            return $dispatched;
        }
        if ($event === 'beganTransaction' && $this->transactionLevel() === 1) {
            $this->pendingEntries = [];
            $this->newestHeld = [];
            $this->changedWithoutEntry = [];
            $this->unrecordedWrites = [];
        } elseif ($event === 'committed') {
            $level = $this->transactionLevel();
            foreach ($this->pendingEntries as $index => $held) {
                $this->pendingEntries[$index]['level'] = min($held['level'], $level);
            }
            foreach ($this->changedWithoutEntry as $index => $held) {
                $this->changedWithoutEntry[$index]['level'] = min($held['level'], $level);
            }
            $this->unrecordedWrites = array_map(static fn (int $marked): int => min($marked, $level), $this->unrecordedWrites);
        }

        return parent::fireConnectionEvent($event);
    }

    /**
     * Roll back to a level, and drop the entries and marks made above it.
     *
     * @param  int  $toLevel  The level kept: 0 for the whole transaction.
     *
     * @throws \Throwable When the database refuses the rollback.
     */
    #[\Override]
    protected function performRollBack(mixed $toLevel): void
    {
        $this->pendingEntries = array_values(array_filter(
            $this->pendingEntries,
            static fn (array $held): bool => $held['level'] <= $toLevel,
        ));
        $this->indexHeldEntries();
        $this->changedWithoutEntry = array_values(array_filter(
            $this->changedWithoutEntry,
            static fn (array $held): bool => $held['level'] <= $toLevel,
        ));
        $this->unrecordedWrites = array_values(array_filter($this->unrecordedWrites, static fn (int $marked): bool => $marked <= $toLevel));
        parent::performRollBack($toLevel);
    }

    /**
     * Write the held entries to the trail, inside the transaction about to commit.
     *
     * @throws \Throwable When they could not be written or a mark stands, after rolling the transaction back.
     */
    private function writeHeldEntries(): void
    {
        if ($this->unrecordedWrites !== []) {
            $this->rollBackWhole();

            throw new AuditPathViolation('A record was written without its audit entry, so the transaction was rolled back (AUD-1).');
        }
        $this->changedWithoutEntry = [];
        if ($this->pendingEntries === []) {
            return;
        }
        $entries = array_column($this->pendingEntries, 'entry');
        $this->pendingEntries = [];
        $this->newestHeld = [];
        try {
            $this->recordServices()->chainWriter->append($this, $entries, $this->transactionId());
        } catch (\Throwable $failure) {
            $this->rollBackWhole();

            throw $failure;
        }
    }

    /**
     * A new id for the transaction about to commit: two of the system's ids joined, so it is never taken
     * for a record's or an entry's id, and has the shape of a request id ({@see RequestIds}).
     */
    private function transactionId(): string
    {
        $ids = $this->recordServices()->publicIds;

        return $ids->next()->value.$ids->next()->value;
    }

    /**
     * Roll the whole transaction back, so Laravel counts none open. A rollback that itself fails leaves
     * the first failure to be the one thrown: the database ends a transaction whose session is gone.
     */
    private function rollBackWhole(): void
    {
        try {
            $this->rollBack(0);
        } catch (\Throwable) {
            $this->transactions = 0;
        }
    }
}

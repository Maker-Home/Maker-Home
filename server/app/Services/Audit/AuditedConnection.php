<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Support\Audit\AuditPathViolation;
use App\Support\Audit\PendingEntry;
use App\Support\Audit\RecordServices;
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
 * are about are handed to the listeners of changed records ({@see ChangedRecordsDispatcher}), each under a
 * savepoint of its own; and then the held entries are written to the trail inside the transaction
 * ({@see AuditChainWriter}). Nothing runs between that write and the commit itself.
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
     * Hold an entry until the transaction it was made in commits.
     *
     * @param  PendingEntry  $entry  The entry.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function holdAuditEntry(PendingEntry $entry): void
    {
        if ($this->transactionLevel() === 0) {
            throw new \LogicException('An audit entry is held only inside a transaction.');
        }
        $this->pendingEntries[] = ['level' => $this->transactionLevel(), 'entry' => $entry];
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
            if ($this->pendingEntries !== [] && $this->unrecordedWrites === []) {
                try {
                    $this->recordServices()->changedRecords->hand($this, array_column($this->pendingEntries, 'entry'));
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
            $this->unrecordedWrites = [];
        } elseif ($event === 'committed') {
            $level = $this->transactionLevel();
            foreach ($this->pendingEntries as $index => $held) {
                $this->pendingEntries[$index]['level'] = min($held['level'], $level);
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
        if ($this->pendingEntries === []) {
            return;
        }
        $entries = array_column($this->pendingEntries, 'entry');
        $this->pendingEntries = [];
        try {
            $this->recordServices()->chainWriter->append($this, $entries);
        } catch (\Throwable $failure) {
            $this->rollBackWhole();

            throw $failure;
        }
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

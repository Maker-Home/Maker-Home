<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Support\Audit\PendingEntry;
use App\Support\Audit\RecordServices;
use Closure;
use Illuminate\Database\PostgresConnection;

/**
 * Laravel's PostgreSQL connection with the audit path built in: every connection the application makes
 * is one of these (the audit service provider registers it as the `pgsql` driver's connection).
 *
 * Two things are added. Every statement's text goes to the connection's {@see WriteGuard} before it is
 * sent, through Laravel's `beforeExecuting` hook, which every query method passes through; a read costs
 * one anchored match and one search of its text. And the audit entries of the open transaction are held
 * here, each with the transaction level it was made at: as the outermost transaction is about to commit
 * they are written to the trail inside it ({@see AuditChainWriter}), when a savepoint is rolled back the
 * entries made inside it are dropped, when a savepoint is released its entries join the level around it,
 * and a new outermost transaction starts with none. The entries are written from Laravel's own
 * `committing` step, which both `transaction()` and `commit()` take, so a commit cannot skip it.
 *
 * When writing the entries fails, the database transaction is rolled back before the failure is thrown,
 * so a change never commits without its entries.
 */
final class AuditedConnection extends PostgresConnection
{
    /** @var list<array{level: int, entry: PendingEntry}> The open transaction's entries, oldest first. */
    private array $pendingEntries = [];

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
     * How many entries the open transaction holds.
     */
    public function heldAuditEntryCount(): int
    {
        return count($this->pendingEntries);
    }

    /**
     * Laravel's transaction steps, with the trail's work at each: write the entries before the outermost
     * commit, move a released savepoint's entries out a level, and start a new transaction with none.
     *
     * @param  string  $event  The step's name: `beganTransaction`, `committing`, `committed` or `rollingBack`.
     * @return mixed What the event dispatcher returned.
     *
     * @throws \Throwable When the entries could not be written; the transaction is rolled back first.
     */
    #[\Override]
    protected function fireConnectionEvent(mixed $event): mixed
    {
        if ($event === 'beganTransaction' && $this->transactionLevel() === 1) {
            $this->pendingEntries = [];
        } elseif ($event === 'committing') {
            $this->writeHeldEntries();
        } elseif ($event === 'committed') {
            foreach ($this->pendingEntries as $index => $held) {
                $this->pendingEntries[$index]['level'] = min($held['level'], $this->transactionLevel());
            }
        }

        return parent::fireConnectionEvent($event);
    }

    /**
     * Roll back to a level, and drop the entries made above it.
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
        parent::performRollBack($toLevel);
    }

    /**
     * Write the held entries to the trail, inside the transaction about to commit.
     *
     * @throws \Throwable When they could not be written, after rolling the transaction back.
     */
    private function writeHeldEntries(): void
    {
        if ($this->pendingEntries === []) {
            return;
        }
        $entries = array_column($this->pendingEntries, 'entry');
        $this->pendingEntries = [];
        try {
            $this->recordServices()->chainWriter->append($this, $entries);
        } catch (\Throwable $failure) {
            $pdo = $this->getPdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $failure;
        }
    }
}

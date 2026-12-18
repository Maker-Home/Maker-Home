<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Contracts\ChangedRecordsListener;
use App\Enums\AuditAction;
use App\Enums\AuditEntryType;
use App\Support\Audit\ChangedRecord;
use App\Support\Audit\ChangedRecordsListeners;
use App\Support\Audit\PendingEntry;
use Psr\Log\LoggerInterface;

/**
 * The audit path's one listener point (docs/design.md AUD-1): just before a transaction commits, after its committing
 * listeners have run and before its entries are written, it hands the types and the public ids of the
 * records the transaction made, changed or removed to every registered listener ({@see
 * ChangedRecordsListener}). It hands them from the entries held for the commit, and the records written
 * with no entry (a write of excluded columns alone, as a touch is), so a change rolled back, whose entries
 * were dropped with it, is handed to nobody; a reading, an export and a removal of kept-apart
 * values change no record and are not handed on. It names no listener and no part.
 *
 * Each listener is made, and runs, under a savepoint of its own. One that throws, or that cannot be made,
 * is rolled back to its savepoint and logged as an error, and so is one that leaves a savepoint of its own
 * open; the transaction goes on to commit, so no listener can break a change. What a listener wrote, a
 * record among it, is held for the commit as any write is.
 */
final readonly class ChangedRecordsDispatcher
{
    /**
     * @param  ChangedRecordsListeners  $listeners  The listeners.
     * @param  LoggerInterface  $log  Where a listener that failed is logged.
     */
    public function __construct(
        private ChangedRecordsListeners $listeners,
        private LoggerInterface $log,
    ) {}

    /**
     * The records the entries are about, each once, in the order first changed.
     *
     * @param  list<PendingEntry>  $entries  The entries held for the commit.
     * @return list<ChangedRecord>
     */
    public static function changedBy(array $entries): array
    {
        $changed = [];
        foreach ($entries as $entry) {
            if ($entry->type !== AuditEntryType::Change || ! in_array($entry->action, [AuditAction::Created, AuditAction::Updated, AuditAction::Deleted], true)) {
                continue;
            }
            $changed[$entry->recordType."\0".$entry->recordPublicId] ??= new ChangedRecord($entry->recordType, $entry->recordPublicId);
        }

        return array_values($changed);
    }

    /**
     * Hand the records the entries are about, and those written with no entry, to every listener, inside
     * the transaction about to commit.
     *
     * @param  AuditedConnection  $connection  The connection, at the outermost level of its transaction.
     * @param  list<PendingEntry>  $entries  The entries held for the commit.
     * @param  list<ChangedRecord>  $withoutEntry  The records a write of excluded columns alone changed.
     */
    public function hand(AuditedConnection $connection, array $entries, array $withoutEntry = []): void
    {
        if ($this->listeners->count() === 0) {
            return;
        }
        $changed = [];
        foreach ([...self::changedBy($entries), ...$withoutEntry] as $record) {
            $changed[$record->type."\0".$record->publicId] ??= $record;
        }
        $changed = array_values($changed);
        if ($changed === []) {
            return;
        }
        $level = $connection->transactionLevel();
        for ($place = 0; $place < $this->listeners->count(); $place++) {
            $listener = null;
            $connection->beginTransaction();
            try {
                $listener = $this->listeners->listener($place);
                $listener->handleChanges($changed);
                if ($connection->transactionLevel() !== $level + 1) {
                    throw new \LogicException('The listener left its savepoint at level '.$connection->transactionLevel().'.');
                }
                $connection->commit();
            } catch (\Throwable $failure) {
                if ($connection->transactionLevel() > $level) {
                    $connection->rollBack($level);
                }
                $this->log->error('A listener to changed records failed, and the change commits without what it did', [
                    'listener' => $listener === null ? 'not made' : $listener::class,
                    'failure' => $failure::class,
                    'records' => count($changed),
                ]);
            }
        }
    }
}

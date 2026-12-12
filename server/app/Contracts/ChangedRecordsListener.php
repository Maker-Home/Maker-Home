<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\Audit\ChangedRecord;
use App\Support\Audit\ChangedRecordsListeners;

/**
 * Hears, just before a transaction commits, which records it changed (docs/design.md AUD-1): the one listener point
 * of the audit path, registered with {@see ChangedRecordsListeners}. It is told the types and the public
 * ids of the records made, changed or removed, each once, and never a value.
 *
 * It runs inside the transaction, under a savepoint of its own, so what it writes commits with the change
 * and is gone with it: a job it pushes on the job queue exists if and only if the change did. It calls no
 * outside system. A listener that throws is logged as an error and rolled back to its savepoint, and the
 * change commits all the same. A rolled-back change tells it nothing. A record it saves itself is written
 * to the trail and is not told again.
 */
interface ChangedRecordsListener
{
    /**
     * Hear the records a transaction changed.
     *
     * @param  non-empty-list<ChangedRecord>  $records  Each record changed, once, in the order first changed.
     */
    public function handleChanges(array $records): void;
}

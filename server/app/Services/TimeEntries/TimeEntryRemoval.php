<?php

declare(strict_types=1);

namespace App\Services\TimeEntries;

use App\Contracts\Sessions\RecordedTimesRemoval;
use App\Models\TimeEntries\TimeEntry;

/**
 * The time entries of a class given another start (docs/design.md INS-2, EVT-11): each is removed through
 * the audit path, inside the transaction that moves the class, so the trail keeps the times it had. A class
 * whose start stays, or that is canceled, keeps its entries.
 */
final readonly class TimeEntryRemoval implements RecordedTimesRemoval
{
    /**
     * Remove each entry of the class.
     *
     * @param  int  $sessionKey  The session's row key.
     */
    #[\Override]
    public function deleteForSession(int $sessionKey): void
    {
        foreach (TimeEntry::query()->where('session_id', $sessionKey)->orderBy('id')->lockForUpdate()->get()->all() as $entry) {
            $entry->delete();
        }
    }
}

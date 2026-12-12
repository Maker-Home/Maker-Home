<?php

declare(strict_types=1);

namespace App\Services\TimeEntries;

use App\Contracts\Events\ClassEnding;
use App\Models\Events\Event;

/**
 * Submitting a class's attendance ends the class (docs/design.md INS-2, POR-12): for a class that is timed,
 * the moment is recorded as the stop of each instructor who started a meeting whose times can still be
 * taken, inside the submission's transaction ({@see TimeEntries::ending()}). While the migration that adds
 * the table of time entries is pending, nothing is recorded, and attendance is submitted as before.
 */
final readonly class TimeEntryClassEnding implements ClassEnding
{
    /**
     * @param  TimeEntriesTable  $table  Whether the table of time entries is there yet.
     * @param  TimeEntries  $entries  Records the stops.
     */
    public function __construct(
        private TimeEntriesTable $table,
        private TimeEntries $entries,
    ) {}

    /**
     * Record each stop the submission makes.
     *
     * @param  Event  $event  The class, its row locked by the submission.
     * @param  \DateTimeImmutable  $at  The moment of the submission.
     */
    #[\Override]
    public function recordEnding(Event $event, \DateTimeImmutable $at): void
    {
        if (! $this->table->isThere()) {
            return;
        }
        $this->entries->ending($event, $at);
    }
}

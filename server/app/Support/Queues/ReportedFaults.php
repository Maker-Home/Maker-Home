<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Services\Queues\Facts\SystemFaults;

/**
 * What a fault that Laravel's handler is about to report is shown as in the system faults queue
 * (docs/design.md LOG-5, R107): each fault shows once. A queued job's failed try is reported by the
 * handler, and the job is the queue's item once it fails for good, so the report of the try carries
 * {@see SystemFaults::SHOWN_AS} and is not a second item. The mark is kept on the failure itself, by
 * identity, and is gone with it, so it reaches the report of that failure and no other line.
 */
final class ReportedFaults
{
    /** @var \WeakMap<\Throwable, string> What each marked failure is shown as. */
    private \WeakMap $shownAs;

    /**
     * Start with nothing marked.
     */
    public function __construct()
    {
        $this->shownAs = new \WeakMap;
    }

    /**
     * Mark a failure as shown by its own record.
     *
     * @param  \Throwable  $failure  The failure about to be reported.
     * @param  string  $shownAs  What it is shown as: one of {@see SystemFaults}'s `SHOWN_AS_` values.
     */
    public function mark(\Throwable $failure, string $shownAs): void
    {
        $this->shownAs[$failure] = $shownAs;
    }

    /**
     * What the report of a failure adds to its line.
     *
     * @param  \Throwable  $failure  The failure being reported.
     * @return array<string, string> The mark, or nothing for a failure not marked.
     */
    public function contextOf(\Throwable $failure): array
    {
        $shownAs = $this->shownAs[$failure] ?? null;

        return $shownAs === null ? [] : [SystemFaults::SHOWN_AS => $shownAs];
    }
}

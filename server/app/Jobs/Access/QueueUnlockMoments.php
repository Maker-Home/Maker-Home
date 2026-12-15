<?php

declare(strict_types=1);

namespace App\Jobs\Access;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Access\UnlockMoments;

/**
 * After a change of a session's unlocks at some places, queues the moments there from now to the end of the
 * clock's next window (docs/design.md HW-7, EVT-39), each to be announced at its own second. Run twice, it
 * queues twice, which costs one more read of the hardware there.
 */
final class QueueUnlockMoments extends QueuedJob
{
    /**
     * @param  list<int>  $areaKeys  The areas, by row key.
     * @param  list<int>  $toolKeys  The tools, by row key.
     */
    public function __construct(
        public readonly array $areaKeys,
        public readonly array $toolKeys,
    ) {}

    /**
     * Queue them.
     *
     * @param  UnlockMoments  $moments  Finds and queues each moment.
     */
    public function handle(UnlockMoments $moments): void
    {
        $moments->queuePlaces($this->areaKeys, $this->toolKeys);
    }
}

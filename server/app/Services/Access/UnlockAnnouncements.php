<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\Access\UnlockChanges;
use App\Jobs\Access\QueueUnlockMoments;
use App\Services\Hardware\HardwareChanges;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * What the access part does when a session's unlocks change at some places (docs/design.md HW-7, EVT-39): it
 * announces `hardware.changed` at once to the hardware there, in the change's own transaction, and queues a
 * job that asks the one decider for the moments up to the clock's next window there
 * ({@see UnlockMoments::queuePlaces()}), so none waits for the scheduler. The decider is asked in that job and
 * not here, since the events part that tells this is itself read by the decider.
 */
final readonly class UnlockAnnouncements implements UnlockChanges
{
    /** The fields of a piece's answer a change of its place's unlock changes. */
    public const array FIELDS = ['unlockedUntil', 'unlockedFor'];

    /**
     * @param  HardwareChanges  $changes  Announces to the hardware at a place.
     * @param  Dispatcher  $bus  Queues the job that finds the moments.
     */
    public function __construct(
        private HardwareChanges $changes,
        private Dispatcher $bus,
    ) {}

    /**
     * A session's unlocks changed at some places: announce to the hardware there now, and queue the job that
     * queues their moments. The caller is inside the change's transaction, so the job is written with it.
     *
     * @param  list<int>  $areaKeys  The areas, by row key.
     * @param  list<int>  $toolKeys  The tools, by row key.
     */
    #[\Override]
    public function handleChange(array $areaKeys, array $toolKeys): void
    {
        $areaKeys = array_values(array_unique($areaKeys));
        $toolKeys = array_values(array_unique($toolKeys));
        if ($areaKeys === [] && $toolKeys === []) {
            return;
        }
        $this->changes->announceAtPlaces($areaKeys, $toolKeys, self::FIELDS);
        $this->bus->dispatch(new QueueUnlockMoments($areaKeys, $toolKeys));
    }
}

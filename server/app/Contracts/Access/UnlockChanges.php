<?php

declare(strict_types=1);

namespace App\Contracts\Access;

/**
 * What the events part tells the access part when a session's times, state or unlocks change (docs/design.md
 * HW-7, EVT-39): the places it kept or keeps unlocked, before and after the change, once for each save, in
 * the transaction of the change. The access part announces at once to the hardware at those places, and
 * queues the moments the one decider's answer changes there before its clock looks next. A private session is
 * told as any other. It decides nothing about what is unlocked.
 */
interface UnlockChanges
{
    /**
     * A session's unlocks changed at some places.
     *
     * @param  list<int>  $areaKeys  The areas, by row key.
     * @param  list<int>  $toolKeys  The tools, by row key.
     */
    public function handleChange(array $areaKeys, array $toolKeys): void;
}

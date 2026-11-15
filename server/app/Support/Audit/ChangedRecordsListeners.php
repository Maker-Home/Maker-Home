<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Contracts\ChangedRecordsListener;

/**
 * The listeners the audit path tells which records a transaction changed (docs/design.md AUD-1): each part
 * that keeps something in step with the records adds its listener here once, from its own
 * service provider. A listener is made the first time a transaction tells it, so nothing is built at boot.
 */
final class ChangedRecordsListeners
{
    /** @var list<\Closure(): ChangedRecordsListener> What makes each listener. */
    private array $makers = [];

    /** @var array<int, ChangedRecordsListener> Each listener made, by its place. */
    private array $made = [];

    /**
     * Add a listener.
     *
     * @param  \Closure(): ChangedRecordsListener  $make  Makes it, once.
     */
    public function add(\Closure $make): void
    {
        $this->makers[] = $make;
    }

    /**
     * How many listeners are added.
     */
    public function count(): int
    {
        return count($this->makers);
    }

    /**
     * One listener, by its place in the order added, made the first time it is asked for.
     *
     * @param  int  $place  Its place, from 0.
     *
     * @throws \OutOfRangeException When no listener has the place.
     */
    public function listener(int $place): ChangedRecordsListener
    {
        $make = $this->makers[$place] ?? throw new \OutOfRangeException("No listener to changed records has the place {$place}.");

        return $this->made[$place] ??= $make();
    }
}

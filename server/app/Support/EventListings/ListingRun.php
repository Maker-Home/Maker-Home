<?php

declare(strict_types=1);

namespace App\Support\EventListings;

use App\Models\Events\Event;

/**
 * An event's run as its one listing sees it (docs/design.md EVT-13, EVT-15, R421): the first event of the
 * run, which holds the listing, the events of the run that still stand (published, not canceled), and
 * whether every meeting of the run is over. An event with no repeats is a run of one.
 */
final readonly class ListingRun
{
    /**
     * @param  Event  $head  The first event of the run.
     * @param  list<Event>  $standing  The events of the run that are published and not canceled, in time order.
     * @param  bool  $over  Whether every meeting of the run's published events has ended.
     * @param  bool  $repeats  Whether the run has repeats, so its listing names the dates still to come.
     */
    public function __construct(
        public Event $head,
        public array $standing,
        public bool $over,
        public bool $repeats,
    ) {}

    /**
     * Whether the run is canceled: none of its events stands.
     */
    public function canceled(): bool
    {
        return $this->standing === [];
    }
}

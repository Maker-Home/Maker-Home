<?php

declare(strict_types=1);

namespace App\Support\SessionListings;

use App\Models\Sessions\Session;

/**
 * A session's run as its one listing sees it (docs/design.md EVT-13, EVT-15, R421): the first session of the
 * run, which holds the listing, the sessions of the run that still stand (published, not canceled), and
 * whether every session of the run is over. A session with no repeats is a run of one.
 */
final readonly class ListingRun
{
    /**
     * @param  Session  $head  The first session of the run.
     * @param  list<Session>  $standing  The sessions of the run that are published and not canceled, in time order.
     * @param  bool  $over  Whether every one of the run's published sessions has ended.
     * @param  bool  $repeats  Whether the run has repeats, so its listing names the dates still to come.
     */
    public function __construct(
        public Session $head,
        public array $standing,
        public bool $over,
        public bool $repeats,
    ) {}

    /**
     * Whether the run is canceled: none of its sessions stands.
     */
    public function canceled(): bool
    {
        return $this->standing === [];
    }
}

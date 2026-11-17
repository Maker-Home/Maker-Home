<?php

declare(strict_types=1);

namespace App\Contracts\Queues;

use App\Enums\Queues\HeldType;
use App\Services\Queues\Facts\LeavingSources;
use App\Support\Queues\HeldCount;

/**
 * One type of thing a person may still hold when their membership lapses or ends (docs/design.md MEM-19,
 * QUE-3, P6): the part that keeps those things implements one and adds it to {@see LeavingSources} under
 * its type, from its own service provider, so the Leaving queue names no other part.
 *
 * A source reads the records its part already keeps and writes nothing. It answers for anyone, member or
 * not: the queue decides who is leaving. What it costs does not grow with the number of people asked
 * about: it reads its records in a fixed number of statements.
 */
interface LeavingSource
{
    /**
     * The type of thing it counts.
     */
    public function type(): HeldType;

    /**
     * What each of some people holds now, or what everyone holds.
     *
     * @param  ?list<int>  $personKeys  The people's row keys; null for everyone who holds something.
     * @return array<int, HeldCount> By the people's row keys, of its own type; a person who holds none is left out.
     */
    public function heldBy(?array $personKeys): array;
}

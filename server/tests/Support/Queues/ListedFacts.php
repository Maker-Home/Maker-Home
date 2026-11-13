<?php

declare(strict_types=1);

namespace Tests\Support\Queues;

use App\Contracts\Queues\QueueReader;
use App\Support\Queues\QueueFact;

/**
 * A queue reader for tests: it answers the facts it was given, and counts how often it was asked.
 */
final class ListedFacts implements QueueReader
{
    /** How many times its items were asked for. */
    public int $asked = 0;

    /**
     * @param  list<QueueFact>  $facts  The items it answers.
     */
    public function __construct(public array $facts) {}

    /**
     * The items it was given.
     *
     * @return list<QueueFact>
     */
    #[\Override]
    public function items(): array
    {
        $this->asked++;

        return $this->facts;
    }
}

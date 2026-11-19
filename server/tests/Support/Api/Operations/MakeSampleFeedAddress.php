<?php

declare(strict_types=1);

namespace Tests\Support\Api\Operations;

use App\Http\Resources\CalendarFeeds\CalendarFeedAddress;

/**
 * An operation whose answer carries a secret that works on its own, for the route walk's own test.
 */
final readonly class MakeSampleFeedAddress
{
    /**
     * A secret address, never given: the walk reads the declared answer alone.
     *
     * @throws \LogicException Always: the walk never calls it.
     */
    public function __invoke(): CalendarFeedAddress
    {
        throw new \LogicException('The route walk reads this answer\'s type and never calls it.');
    }
}

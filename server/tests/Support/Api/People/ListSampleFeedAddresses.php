<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

/**
 * An operation whose answer carries a secret that works on its own below its top level, inside a list,
 * for the route walk's own test.
 */
final readonly class ListSampleFeedAddresses
{
    /**
     * Some secret addresses, never given: the walk reads the declared answer alone.
     *
     * @throws \LogicException Always: the walk never calls it.
     */
    public function __invoke(): SampleFeedAddresses
    {
        throw new \LogicException('The route walk reads this answer\'s type and never calls it.');
    }
}

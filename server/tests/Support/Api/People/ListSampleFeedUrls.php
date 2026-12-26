<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

/**
 * An operation whose answer carries a secret that works on its own below its top level, inside a list,
 * for the route walk's own test.
 *
 * It exists only for the tests.
 */
final readonly class ListSampleFeedUrls
{
    /**
     * Some secret addresses, never given: the walk reads the declared answer alone.
     *
     * @throws \LogicException Always: the walk never calls it.
     */
    public function __invoke(): SampleFeedUrls
    {
        throw new \LogicException('The route walk reads this answer\'s type and never calls it.');
    }
}

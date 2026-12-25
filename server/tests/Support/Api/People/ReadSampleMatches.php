<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

/**
 * A read that answers a list's items and no page, which no lookup a protection caps excuses, for the route
 * walk's own test.
 *
 * It answers nothing: the walk reads the declared answer alone.
 */
final readonly class ReadSampleMatches
{
    /**
     * Some matches, never given.
     *
     * @throws \LogicException Always: the walk never calls it.
     */
    public function __invoke(): SampleMatches
    {
        throw new \LogicException('The route walk reads this answer\'s type and never calls it.');
    }
}

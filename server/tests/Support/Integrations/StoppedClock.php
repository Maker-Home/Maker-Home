<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use Psr\Clock\ClockInterface;

/**
 * A clock that stands at one moment, for the conformance suites, which run without the application.
 */
final readonly class StoppedClock implements ClockInterface
{
    /**
     * @param  \DateTimeImmutable  $at  The moment it shows.
     */
    public function __construct(private \DateTimeImmutable $at) {}

    /**
     * The moment it shows.
     */
    #[\Override]
    public function now(): \DateTimeImmutable
    {
        return $this->at;
    }
}

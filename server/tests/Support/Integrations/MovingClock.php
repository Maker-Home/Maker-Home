<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use Psr\Clock\ClockInterface;

/**
 * A clock a test moves on by seconds, for a provider's test that runs without the application.
 */
final class MovingClock implements ClockInterface
{
    /**
     * @param  \DateTimeImmutable  $at  The moment it shows first.
     */
    public function __construct(private \DateTimeImmutable $at) {}

    /**
     * Move it on.
     *
     * @param  int  $seconds  How far.
     */
    public function advance(int $seconds): void
    {
        $this->at = $this->at->modify('+'.$seconds.' seconds');
    }

    /**
     * The moment it shows.
     */
    #[\Override]
    public function now(): \DateTimeImmutable
    {
        return $this->at;
    }
}

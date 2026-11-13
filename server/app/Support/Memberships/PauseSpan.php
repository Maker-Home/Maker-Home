<?php

declare(strict_types=1);

namespace App\Support\Memberships;

/**
 * One pause as standing reads it (docs/design.md MEM-8): from its first day until the first day not
 * paused, each `Y-m-d`.
 */
final readonly class PauseSpan
{
    /**
     * @param  string  $startsOn  The first day paused.
     * @param  ?string  $resumesOn  The first day not paused; null while it holds until resumed.
     */
    public function __construct(
        public string $startsOn,
        public ?string $resumesOn,
    ) {}

    /**
     * Whether it pauses a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    public function covers(string $day): bool
    {
        return $this->startsOn <= $day && ($this->resumesOn === null || $day < $this->resumesOn);
    }
}

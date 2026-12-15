<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * One date a listing names, a session's start and end (docs/design.md EVT-13): one session's, or each of a
 * run of repeats'.
 */
final readonly class SessionListingDate
{
    /**
     * @param  \DateTimeImmutable  $startsAt  When it starts.
     * @param  \DateTimeImmutable  $endsAt  When it ends.
     *
     * @throws PluginNonsense When it does not end after it starts.
     */
    public function __construct(
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
    ) {
        if ($endsAt <= $startsAt) {
            throw new PluginNonsense('A date ends after it starts.');
        }
    }
}

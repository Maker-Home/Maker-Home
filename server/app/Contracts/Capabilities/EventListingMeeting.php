<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * One meeting of an event, as a listing names it (docs/design.md EVT-13).
 */
final readonly class EventListingMeeting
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
            throw new PluginNonsense('A meeting ends after it starts.');
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Support\PublicId;

/**
 * A person's warning for a missed class, as their own read gives it (docs/design.md EVT-21): their latest
 * counted no-show at the first step of the ladder that is not acknowledged, with its class.
 */
final readonly class NoShowWarningView
{
    /**
     * @param  PublicId  $registrationId  The registration that is the no-show.
     * @param  PublicId  $eventId  Its class.
     * @param  string  $eventTitle  The class's title.
     * @param  string  $endsOn  The day the class ended where the organization is, `Y-m-d`.
     */
    public function __construct(
        public PublicId $registrationId,
        public PublicId $eventId,
        public string $eventTitle,
        public string $endsOn,
    ) {}
}

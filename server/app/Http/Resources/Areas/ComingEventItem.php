<?php

declare(strict_types=1);

namespace App\Http\Resources\Areas;

use App\Support\Contract\Derived;
use App\Support\PublicId;

/**
 * A coming event held in an area that retiring it would move, as the preview names it (docs/design.md
 * ACC-29, EVT-25): its id, its title and when its next meeting not yet ended starts, given only where the
 * caller may read the event.
 */
final readonly class ComingEventItem
{
    /**
     * @param  PublicId  $id  The event's id.
     * @param  string  $name  Its title.
     * @param  \DateTimeImmutable  $nextMeetingStart  When its next meeting not yet ended starts. Derived.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        #[Derived] public \DateTimeImmutable $nextMeetingStart,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Models\Hardware\Hardware;

/**
 * An admin's unlock of one piece of hardware (docs/design.md HW-16), as its record keeps it: when it was
 * made, when it ends, and who made it, a person or an integration key. The one decider counts it as one
 * more span of the place the piece is located at, for that piece alone.
 */
final readonly class HandUnlock
{
    /**
     * @param  \DateTimeImmutable  $startedAt  When it was made.
     * @param  \DateTimeImmutable  $endsAt  When it ends, its end not included.
     * @param  ?int  $personKey  The row key of the person who made it; null where a key called alone.
     * @param  ?int  $integrationKeyKey  The row key of the integration key that made it, where a key called alone; null otherwise.
     */
    public function __construct(
        public \DateTimeImmutable $startedAt,
        public \DateTimeImmutable $endsAt,
        public ?int $personKey,
        public ?int $integrationKeyKey,
    ) {}

    /**
     * The unlock of a piece that holds at a moment; null where none holds.
     *
     * @param  Hardware  $hardware  The piece.
     * @param  \DateTimeInterface  $at  The moment.
     */
    public static function of(Hardware $hardware, \DateTimeInterface $at): ?self
    {
        $ends = $hardware->unlockEndsAt($at);
        if ($ends === null || $hardware->unlock_started_at === null) {
            return null;
        }

        return new self($hardware->unlock_started_at->toDateTimeImmutable(), $ends, $hardware->unlock_started_by_person_id, $hardware->unlock_started_by_integration_key_id);
    }
}

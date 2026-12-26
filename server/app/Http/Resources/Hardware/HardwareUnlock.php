<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * An admin's unlock of a piece of hardware that holds now (HW-16): when it ends and when it
 * was made, and who made it. While it holds the door stays open, or the machine stays switched on, for
 * anyone, and nobody who uses it is recorded.
 */
#[Example(['endsAt' => '2030-05-04T22:00:00Z', 'startedAt' => '2030-05-04T18:00:00Z'])]
final readonly class HardwareUnlock
{
    /**
     * @param  \DateTimeInterface  $endsAt  When it ends, later than now. From then on the piece is locked, unless a session still holds its place unlocked.
     * @param  \DateTimeInterface  $startedAt  When it was made.
     * @param  ?Reference  $startedBy  Who made it; null where an integration key called alone, where they are gone, or the caller may not see that person's name or this hardware.
     * @param  ?Reference  $startedByIntegrationKey  The integration key that made it, where a key called alone and the caller may see this hardware; null otherwise.
     */
    public function __construct(
        public \DateTimeInterface $endsAt,
        public \DateTimeInterface $startedAt,
        #[References('person')] public ?Reference $startedBy,
        #[References('integrationKey')] public ?Reference $startedByIntegrationKey,
    ) {}
}

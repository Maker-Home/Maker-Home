<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Support\PublicId;

/**
 * An item of a queue that counts repeats, as the occurrences it groups make it now (docs/design.md QUE-2,
 * P6): its id, made from the queue, the type of record and the fingerprint, so it is the same at every read
 * and across repeats; the fingerprint, by which its assignment, its notes and its resolutions are kept; how
 * many occurrences it counts, since the last resolution and within the age; the newest; and the last
 * resolution where the item came back after one. The first counted is the item's `since`. Computed when
 * asked and never stored.
 */
final readonly class FaultGroup
{
    /**
     * @param  PublicId  $id  The item's id.
     * @param  string  $fingerprint  What its occurrences share ({@see FaultFingerprints}).
     * @param  int  $count  How many occurrences it counts.
     * @param  \DateTimeImmutable  $lastSeenAt  When the newest was.
     * @param  ?QueueResolutionFacts  $lastResolution  Who resolved it last and when, where it came back after a resolution; null where it was never resolved.
     */
    public function __construct(
        public PublicId $id,
        public string $fingerprint,
        public int $count,
        public \DateTimeImmutable $lastSeenAt,
        public ?QueueResolutionFacts $lastResolution,
    ) {}
}

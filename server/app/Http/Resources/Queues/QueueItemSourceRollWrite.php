<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Enums\BillingSwitch\SourceRollWanted;
use App\Enums\BillingSwitch\SourceRollWriteOutcome;
use App\Support\Queues\SourceRollWriteFacts;

/**
 * What the hourly write of the import source's roll last did for the person of an item of the queue out
 * of step with the source, as the API gives it (docs/design.md MIG-42): written, what it would write while
 * writing is off, refused by the source, or left for the membership role, with what it was to show, the
 * last day paid it carried, why, and when.
 */
final readonly class QueueItemSourceRollWrite
{
    /**
     * @param  SourceRollWriteOutcome  $outcome  What came of it.
     * @param  SourceRollWanted  $wanted  What the person's record at the source was to show.
     * @param  ?string  $paidThrough  The last day paid it carried, `Y-m-d`; null for a write that carries none.
     * @param  ?string  $detail  Why, where the source refused it or it was left for the membership role; null otherwise.
     * @param  \DateTimeInterface  $at  When.
     */
    public function __construct(
        public SourceRollWriteOutcome $outcome,
        public SourceRollWanted $wanted,
        public ?string $paidThrough,
        public ?string $detail,
        public \DateTimeInterface $at,
    ) {}

    /**
     * The answer for the last write.
     *
     * @param  SourceRollWriteFacts  $facts  What the job kept.
     */
    public static function of(SourceRollWriteFacts $facts): self
    {
        return new self($facts->outcome, $facts->wanted, $facts->paidThrough, $facts->detail, $facts->at);
    }
}

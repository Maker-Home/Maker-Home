<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Enums\BillingSwitch\SourceRollWanted;
use App\Support\PublicId;
use App\Support\Queues\SourceRollFacts;

/**
 * What the import source should show of one person a membership this system bills covers, as the API
 * gives it on an item of the queue out of step with the source (docs/design.md MIG-42): the membership,
 * whether the person should be in force, not in force or added there, the last day the source says the
 * person's record is paid through and the last day the membership is paid for here.
 */
final readonly class QueueItemSourceRoll
{
    /**
     * @param  PublicId  $membershipId  The membership billed here that covers the person.
     * @param  SourceRollWanted  $wanted  What the source should show of the person.
     * @param  ?string  $sourcePaidThrough  The last day the source says the person's record is paid through, `Y-m-d`; null where the source gives none.
     * @param  ?string  $paidThroughHere  The last day the membership is paid for here, `Y-m-d`; null where none is.
     */
    public function __construct(
        public PublicId $membershipId,
        public SourceRollWanted $wanted,
        public ?string $sourcePaidThrough,
        public ?string $paidThroughHere,
    ) {}

    /**
     * The answer for what the source should show.
     *
     * @param  SourceRollFacts  $facts  What the queue found.
     */
    public static function of(SourceRollFacts $facts): self
    {
        return new self($facts->membershipId, $facts->wanted, $facts->sourcePaidThrough, $facts->paidThroughHere);
    }
}

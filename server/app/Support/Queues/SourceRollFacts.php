<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Enums\BillingSwitch\SourceRollWanted;
use App\Support\PublicId;

/**
 * What an item of the queue Out of step with the source is about (docs/design.md MIG-42, QUE-2, QUE-3):
 * what the import source should show of one person a membership this system bills covers, which
 * membership, the last day the source says it is paid through, and the last day it is paid for here.
 * Computed when the item is read.
 */
final readonly class SourceRollFacts
{
    /**
     * @param  PublicId  $membershipId  The membership billed here that covers the person.
     * @param  SourceRollWanted  $wanted  What the source should show of the person.
     * @param  ?string  $sourcePaidThrough  The last day the source's record that the person is judged by says it is paid through, `Y-m-d`; null where the source gives none.
     * @param  ?string  $paidThroughHere  The last day it is paid for here, `Y-m-d`; null where none is.
     */
    public function __construct(
        public PublicId $membershipId,
        public SourceRollWanted $wanted,
        public ?string $sourcePaidThrough,
        public ?string $paidThroughHere,
    ) {}
}

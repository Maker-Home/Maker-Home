<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\People\Household;

/**
 * What undoing a person's link ended, and what the records it ended had placed (docs/design.md MIG-3,
 * R253): the links of the person's records, the links of those records' memberships, the memberships no
 * record of the source leads to any more, which the source no longer writes and which stay as they are
 * for an admin to settle, and the household the source brought that the person was in: left, their place
 * closed, or still theirs to pay for until a run gives it another payer.
 */
final readonly class UndoneLinks
{
    /**
     * @param  list<ImportLink>  $people  The links of the person's records, ended.
     * @param  list<ImportLink>  $memberships  The links of those records' memberships, ended.
     * @param  list<Membership>  $leftOver  The memberships no live link of the source leads to now.
     * @param  ?Household  $household  The household the source brought that the person still pays for; null for none.
     * @param  ?Household  $left  The household the source brought that the person was taken out of; null for none.
     */
    public function __construct(
        public array $people,
        public array $memberships,
        public array $leftOver,
        public ?Household $household,
        public ?Household $left,
    ) {}
}

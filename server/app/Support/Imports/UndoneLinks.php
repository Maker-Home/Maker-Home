<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\People\Household;

/**
 * What undoing a person's link ended, and what the records it ended had placed that stays where it is
 * (docs/design.md MIG-3, R253): the links of the person's records, the links of those records'
 * memberships, the memberships no record of the source leads to any more, which the source no longer
 * writes, and the household the source brought that the person still has a place in. Nothing of the last
 * two is changed by the undoing: they are for an admin to settle.
 */
final readonly class UndoneLinks
{
    /**
     * @param  list<ImportLink>  $people  The links of the person's records, ended.
     * @param  list<ImportLink>  $memberships  The links of those records' memberships, ended.
     * @param  list<Membership>  $leftOver  The memberships no live link of the source leads to now.
     * @param  ?Household  $household  The household the source brought that the person is in; null for none.
     */
    public function __construct(
        public array $people,
        public array $memberships,
        public array $leftOver,
        public ?Household $household,
    ) {}
}

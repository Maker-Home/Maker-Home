<?php

declare(strict_types=1);

namespace App\Contracts\Memberships;

use App\Models\Memberships\Membership;

/**
 * Where an admin moved the day grace ends for a membership (docs/design.md PAY-26, MEM-17): standing asks
 * it, and nothing else moves that day. It reads and writes nothing. Standing answers a past moment from
 * what held then, so an extension is answered as it stood at the moment asked about, and one made later
 * does not rewrite past standing. A page of people is answered in one read, so it takes a list.
 *
 * Until the membership changes part binds its own, the default answers that no grace was moved.
 */
interface GraceExtensions
{
    /**
     * The day grace ends for each membership whose grace was moved, as it stood at a moment.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  \DateTimeImmutable  $at  The moment: an extension recorded after it is not yet in force.
     * @return array<int, string> The last day of grace, `Y-m-d`, by the membership's row key; a membership
     *                            whose grace was not moved at that moment, so that it ends when its plan
     *                            says, is left out.
     */
    public function graceEndsOn(array $memberships, \DateTimeImmutable $at): array;
}

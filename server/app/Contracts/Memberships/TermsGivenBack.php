<?php

declare(strict_types=1);

namespace App\Contracts\Memberships;

use App\Models\Memberships\Membership;

/**
 * The terms of memberships whose dues were given back with the paid-through day moved back (docs/design.md
 * PAY-10, MEM-6, D223, R567): standing asks it, and a paid span of such a term no longer counts toward the
 * paid-through day. Nothing is stored of the day: which spans count is worked out each time it is asked.
 * It reads and writes nothing else. A page of people is answered in one read, so it takes a list.
 */
interface TermsGivenBack
{
    /**
     * The terms given back of each of some memberships, once for each refund that gave one back.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, list<array{startsOn: string, paidThrough: string}>> Each term's first and last
     *                                                                        day, `Y-m-d`, by the
     *                                                                        membership's row key; a
     *                                                                        membership with none is
     *                                                                        left out.
     */
    public function of(array $memberships): array;
}

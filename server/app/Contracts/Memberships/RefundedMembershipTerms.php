<?php

declare(strict_types=1);

namespace App\Contracts\Memberships;

use App\Models\Memberships\Membership;

/**
 * The terms of memberships whose dues were given back, so that they are not paid (docs/design.md PAY-7,
 * PAY-10, MEM-6, D223, R567): refunded whole with the paid-through day moved back, or paid and then given back
 * whole with a void among what gave them back. Standing asks it, and a paid span of such a term no longer
 * counts toward the paid-through day. Nothing is stored of the day: which spans count is worked out each time it is asked.
 * It reads and writes nothing else. A page of people is answered in one read, so it takes a list.
 */
interface RefundedMembershipTerms
{
    /**
     * The terms given back of each of some memberships, once for each line given back.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, list<array{startsOn: string, paidThrough: ?string}>> Each term's first and last
     *                                                                         day, `Y-m-d`, as its line
     *                                                                         holds them: no last day for
     *                                                                         a first term that waited for
     *                                                                         a program (MEM-24), which
     *                                                                         matches the span its payment
     *                                                                         recorded with no end; by the
     *                                                                         membership's row key; a
     *                                                                         membership with none is left
     *                                                                         out.
     */
    public function getByMembership(array $memberships): array;
}

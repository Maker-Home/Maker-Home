<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Models\Memberships\Membership;

/**
 * A membership canceled while its first term waited for a program (docs/design.md MEM-24): the membership, ended
 * at once, and what of the first term's payment went back to the methods that paid and what became credit.
 */
final readonly class CanceledBeforeStart
{
    /**
     * @param  Membership  $membership  The membership as stored after the cancel.
     * @param  Money  $givenBack  What went back to the methods that paid, tax included.
     * @param  Money  $heldAsCredit  What became credit the payer can spend, where it could not go back there.
     */
    public function __construct(
        public Membership $membership,
        public Money $givenBack,
        public Money $heldAsCredit,
    ) {}
}

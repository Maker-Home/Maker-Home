<?php

declare(strict_types=1);

namespace App\Contracts\Referrals;

use App\Models\Memberships\Membership;
use App\Models\People\Person;

/**
 * Referrals, as joining records them (docs/design.md REF-1, MEM-4): the one call placing a join makes with
 * the code the visitor typed, inside the charge's own transaction and under the locks placing holds. It is
 * never refused and never fails placing: a code that writes no referral is logged and nothing else.
 */
interface JoinReferrals
{
    /**
     * Record that a person joined with a referral code, where every rule of a referral holds: referrals are
     * offered, the code is on file, its holder is in good standing or grace and is not the joiner, the joiner
     * is new, and, unless the setting allows it, the two are not of one household or membership. A person
     * referred before keeps the first referral. Otherwise nothing is written, and one line is logged naming
     * the purchase and the rule, never the code.
     *
     * @param  Person  $joiner  The person who joined.
     * @param  Membership  $membership  The membership the join opened.
     * @param  ?string  $code  The code as typed; null where none was.
     * @param  bool  $newPerson  Whether the join made the person, which makes them new.
     * @param  string  $purchaseId  The purchase's public id, which the log names.
     */
    public function recordReferral(Person $joiner, Membership $membership, ?string $code, bool $newPerson, string $purchaseId): void;
}

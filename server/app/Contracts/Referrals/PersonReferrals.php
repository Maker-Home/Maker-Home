<?php

declare(strict_types=1);

namespace App\Contracts\Referrals;

use App\Support\Referrals\PersonReferralDetails;

/**
 * What a person's record says of their referrals (docs/design.md REF-1, REF-4), as the people part reads it
 * for a person's answer: for a page of people in a fixed number of statements, however many people it holds
 * and however many referrals they made.
 */
interface PersonReferrals
{
    /**
     * The facts of each of some people.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, PersonReferralDetails> By the people's row keys, every one given.
     */
    public function getSummariesByPerson(array $personKeys): array;
}

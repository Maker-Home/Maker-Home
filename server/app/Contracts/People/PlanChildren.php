<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;

/**
 * The children a payer added to a plan (docs/design.md MEM-2, D273, ACC-18): a person added in an age band
 * that ends by 18 is a child on the plan, and until they have signed in once they are given no access card
 * and come in with their parent. What binding a card refuses for them is asked here. The rule is for nobody
 * else without a sign-in, a person the move from the old system brought included. It is the answer the
 * access cards part asks of {@see ChildrenAwaitingSignIn}.
 */
interface PlanChildren extends ChildrenAwaitingSignIn
{
    /**
     * Whether a person is a child a payer added to a plan who has never signed in.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function awaitsSignIn(Person $person): bool;

    /**
     * Whether an age band, named by the age it starts at as the bands are set now, makes a child on a plan:
     * one that ends by 18. A band that starts no band now is a child's while it starts below 18.
     *
     * @param  int  $ageBand  The age the band starts at.
     */
    public function isChildBand(int $ageBand): bool;
}

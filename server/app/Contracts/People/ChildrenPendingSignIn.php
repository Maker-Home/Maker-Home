<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;

/**
 * Whether a person is a child on a plan who has not set up their own way to sign in (docs/design.md D273,
 * ACC-18): such a child is given no access card, and comes in with their parent. The people part answers
 * it ({@see PlanChildren}); where nothing else is bound, the access cards part binds an answer of no for
 * everyone, so no card is refused for this reason.
 */
interface ChildrenPendingSignIn
{
    /**
     * Whether the person is a child on a plan who has never signed in.
     *
     * @param  Person  $person  The person.
     */
    public function isPendingSignIn(Person $person): bool;
}

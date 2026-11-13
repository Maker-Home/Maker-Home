<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;
use App\Support\Refusal;

/**
 * Merging one person's record into another's (docs/design.md MEM-14).
 *
 * In one transaction every reference to the merged person, in every part that holds one, moves to the
 * person kept, each move leaving its own audit entry; then the merged person names the one kept and is
 * found by no lookup again. Both histories stay. Exactly one sign-in survives: where either has one the
 * caller names whose is kept, and the other stops being a sign-in address. `person.merged` is
 * announced. Who may merge, and the fresh proof a merge with a sign-in asks, are the operation's.
 */
interface PersonMerger
{
    /**
     * Merge one person into another.
     *
     * @param  Person  $kept  The record kept.
     * @param  Person  $merged  The record merged into it.
     * @param  ?Person  $keepSignInOf  Whose sign-in is kept, one of the two; null when neither has one.
     * @return Person|Refusal The person kept, or a refusal: `sameRecord` when the two are one,
     *                        `unknownReference` when either was merged already or the sign-in kept is
     *                        neither's, `signInOnRecord` when either has a sign-in and none was chosen,
     *                        or a part's own refusal, such as `householdConflict` from the households
     *                        when the two are in different households.
     */
    public function merge(Person $kept, Person $merged, ?Person $keepSignInOf = null): Person|Refusal;
}

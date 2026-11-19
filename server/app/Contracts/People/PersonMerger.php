<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Merging one person's record into another's (docs/design.md MEM-14).
 *
 * In one transaction every reference to the merged person, in every part that holds one, moves to the
 * person kept, each move leaving its own audit entry; then the merged person names the one kept and is
 * found by no lookup again. Both histories stay. Exactly one sign-in survives: where either has one the
 * caller names whose is kept, and the other stops being a sign-in address. `person.merged` is
 * announced. The record kept takes from the merged one a date of birth, a postal address and an
 * emergency contact it lacks itself (R74). Which operation may merge, and the reauthentication a merge with
 * a sign-in asks, are the operation's; that nobody merges their own record, and that a merge moving a
 * role belongs to a holder of the global admin permission (PRM-7), are answered here, for the caller
 * handed in.
 */
interface PersonMerger
{
    /**
     * Merge one person into another.
     *
     * @param  Person  $kept  The record kept.
     * @param  Person  $merged  The record merged into it.
     * @param  ?Person  $keepSignInOf  Whose sign-in is kept, one of the two; null when neither has one.
     * @param  ?Caller  $by  Who asks for the merge through the API; null where nobody calls it, as a
     *                       fixture builds sample data, and then no caller is refused.
     * @return Person|Refusal The person kept, or a refusal: `sameRecord` when the two are one,
     *                        `ownRecord` when the caller, or the maker of the key that calls, is one of the two, `unavailable` for a key while the update that keeps it has not run, `unknownReference` when
     *                        either was merged already or the sign-in kept is neither's, `signInOnRecord`
     *                        when either has a sign-in and none was chosen, or a part's own refusal:
     *                        `householdConflict` when the two are in different households,
     *                        `dateOfBirthConflict` when both hold a date of birth and the two differ,
     *                        `legalNameConflict` when the legal names differ and an ID check accepted
     *                        the merged person's,
     *                        `roleHolder` when either holds a role and the caller does not hold the
     *                        global admin permission.
     */
    public function merge(Person $kept, Person $merged, ?Person $keepSignInOf = null, ?Caller $by = null): Person|Refusal;
}

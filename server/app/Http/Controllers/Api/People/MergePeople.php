<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Http\Requests\People\MergePeopleRequest;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\People\PersonViews;
use App\Services\Permissions\HoldingNames;
use App\Support\Api\Caller;
use App\Support\People\MergeReference;
use App\Support\Refusal;

/**
 * Merge two records where neither has a sign-in (docs/design.md MEM-14): the record named in the body
 * goes into the one in the path, and both histories stay. Where either has a sign-in the merge is
 * refused with `signInOnRecord`, since it belongs to mergePeopleWithSignIn, a system admin's, with a
 * reauthentication. Nobody merges their own record, and a merge that moves a role belongs to a holder of
 * the global admin permission (PRM-7), as the merge answers.
 */
final readonly class MergePeople
{
    /**
     * @param  PersonRecords  $people  Finds the record merged.
     * @param  PersonMerger  $merger  Merges.
     * @param  PersonViews  $views  Reads what the answer says.
     * @param  HoldingNames  $names  Whether the caller may name a person the body names.
     */
    public function __construct(
        private PersonRecords $people,
        private PersonMerger $merger,
        private PersonViews $views,
        private HoldingNames $names,
    ) {}

    /**
     * Merge them.
     *
     * @param  MergePeopleRequest  $request  The record merged.
     * @param  PersonRecord  $personId  The record kept.
     * @return Person|Refusal The record kept, or a refusal: `unknownReference` for a record merged that
     *                        cannot be found or whose name the caller may not see, `sameRecord`, `signInOnRecord`, `ownRecord` when the caller
     *                        is one of the two, `roleHolder` when either holds a role and the caller is
     *                        not a system admin, `householdConflict` when the two are in different
     *                        households, `dateOfBirthConflict` when their dates of birth differ,
     *                        `legalNameConflict` when their legal names differ and an ID check accepted
     *                        the merged record's, or
     *                        `billingDayConflict` when each pays for a running membership on its own
     *                        billing day.
     */
    public function __invoke(MergePeopleRequest $request, PersonRecord $personId): Person|Refusal
    {
        $shown = $this->names->shownTo(Caller::of($request));
        $merged = $this->people->find($request->mergedPersonId());
        if ($merged === null || ! $shown($merged)) {
            return MergeReference::unknown('mergedPersonId');
        }
        $kept = $this->merger->merge($personId, $merged, null, Caller::of($request));
        if ($kept instanceof Refusal) {
            return $kept;
        }

        return Person::of($this->views->of($kept, Caller::of($request)));
    }
}

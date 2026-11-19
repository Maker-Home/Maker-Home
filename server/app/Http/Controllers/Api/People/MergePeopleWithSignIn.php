<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Http\Requests\People\MergePeopleWithSignInRequest;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\People\PersonViews;
use App\Services\Permissions\HoldingNames;
use App\Support\Api\Caller;
use App\Support\People\MergeReference;
use App\Support\Refusal;

/**
 * Merge two records where either has a sign-in (docs/design.md MEM-14, PRM-2): the record named in the
 * body goes into the one in the path, both histories stay, and exactly one sign-in survives, the one
 * chosen. It belongs to a system admin and asks for a standing reauthentication. The `person.merged` hook tells both addresses. Nobody merges their own record, and a merge
 * that moves a role belongs to a holder of the global admin permission (PRM-7), as the merge answers.
 */
final readonly class MergePeopleWithSignIn
{
    /**
     * @param  PersonRecords  $people  Finds the records named in the body.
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
     * @param  MergePeopleWithSignInRequest  $request  The record merged and whose sign-in is kept.
     * @param  PersonRecord  $personId  The record kept.
     * @return Person|Refusal The record kept, or a refusal: `unknownReference` for a record named that
     *                        cannot be found or whose name the caller may not see, or a sign-in kept that is neither's, `sameRecord`,
     *                        `ownRecord` when the caller is one of the two, `roleHolder` when either
     *                        holds a role and the caller is not a system admin, `householdConflict` when
     *                        the two are in different households, `dateOfBirthConflict` when their
     *                        dates of birth differ, `legalNameConflict` when their legal names differ
     *                        and an ID check accepted the merged record's, or `billingDayConflict` when each pays for a running
     *                        membership on its own billing day.
     */
    public function __invoke(MergePeopleWithSignInRequest $request, PersonRecord $personId): Person|Refusal
    {
        $shown = $this->names->shownTo(Caller::of($request));
        $merged = $this->people->find($request->mergedPersonId());
        if ($merged === null || ! $shown($merged)) {
            return MergeReference::unknown('mergedPersonId');
        }
        $keepSignInOf = $this->people->find($request->keepSignInOfPersonId());
        if ($keepSignInOf === null || ! $shown($keepSignInOf)) {
            return MergeReference::unknown('keepSignInOfPersonId');
        }
        $kept = $this->merger->merge($personId, $merged, $keepSignInOf, Caller::of($request));
        if ($kept instanceof Refusal) {
            return $kept;
        }

        return Person::of($this->views->of($kept, Caller::of($request)));
    }
}

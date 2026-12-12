<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Violations;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Violations\ChangeViolationRequest;
use App\Http\Resources\Violations\Violation;
use App\Models\Violations\Violation as ViolationRecord;
use App\Services\Violations\ViolationAuthorization;
use App\Services\Violations\ViolationOwnRecord;
use App\Services\Violations\ViolationResources;
use App\Services\Violations\Violations;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Change a violation (docs/design.md VIO-8, VIO-9), from its page's Save: what happened, the words for the
 * person, what follows, where and the links, and nothing else. A wrong type or a wrong day is withdrawn and
 * recorded again. A withdrawn violation is not changed. A steward whose holding is limited to an area moves a
 * violation only to a place under it.
 */
final readonly class ChangeViolation
{
    /**
     * @param  Violations  $violations  Changes it.
     * @param  ViolationAuthorization  $authorization  Whether a new place is in a limited caller's reach.
     * @param  ViolationResources  $resources  The answer.
     * @param  ViolationOwnRecord  $own  Whether the violation is the caller's own, or a key's maker's.
     */
    public function __construct(
        private ViolationOwnRecord $own,
        private Violations $violations,
        private ViolationAuthorization $authorization,
        private ViolationResources $resources,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeViolationRequest  $request  The fields sent.
     * @param  ViolationRecord  $violationId  The violation the path names.
     * @return Violation|Refusal A refusal with code `ownRecord` for a violation of the caller's own or a key's maker's; `violationWithdrawn` for a withdrawn one, or `unknownReference`
     *                           for a place unknown or outside a limited caller's reach.
     */
    public function __invoke(ChangeViolationRequest $request, ViolationRecord $violationId): Violation|Refusal
    {
        $own = $this->own->refusalFor(Caller::of($request), $violationId->person_id);
        if ($own !== null) {
            return $own;
        }
        $place = null;
        if ($request->placeSent()) {
            if ($request->placeTwice()) {
                return StandardRefusals::invalidArgument(['toolId' => 'Choose an area or a tool, not both.'], 'Both areaId and toolId were sent; a violation names one place at most.');
            }
            $place = $request->place();
            if ($request->placeUnknown() || ! $this->authorization->isAuthorizedForPlace(Caller::of($request), Permission::MembersViolationEdit, $place)) {
                return RecordViolation::placeRefused();
            }
        }
        $changed = $this->violations->change($violationId, $request->text(), $place);

        return $changed instanceof Refusal ? $changed : $this->resources->one($changed);
    }
}

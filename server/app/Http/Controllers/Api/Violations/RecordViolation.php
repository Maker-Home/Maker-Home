<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Violations;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Violations\RecordViolationRequest;
use App\Http\Resources\Violations\Violation;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Violations\ViolationAuthorization;
use App\Services\Violations\ViolationOwnRecord;
use App\Services\Violations\ViolationResources;
use App\Services\Violations\Violations;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Record a violation on a person (docs/design.md VIO-2, VIO-4, VIO-6, VIO-9): the person page's Record violation
 * calls it, with the type, when it happened, what happened, the words for the person, what follows, where and
 * links; the files follow, each added by addViolationFile. Nobody records one on themselves, and a key never on
 * its maker. A retired type is refused. A steward whose holding is limited to an area records only a violation
 * whose place is under it. The person is told where the type says so, and a threshold reached puts them on the
 * board's task list; nothing is applied by itself. A repeat sent with the same idempotency key answers the
 * violation it first recorded, and records no other.
 */
final readonly class RecordViolation
{
    /**
     * @param  Violations  $violations  Records it.
     * @param  ViolationAuthorization  $authorization  Whether the place is in a limited caller's reach.
     * @param  ActedByCaller  $actors  Who records: the person signed in, or an integration key.
     * @param  ViolationOwnRecord  $own  Whether the record is the caller's own, or a key's maker's.
     * @param  ViolationResources  $resources  The answer.
     */
    public function __construct(
        private Violations $violations,
        private ViolationAuthorization $authorization,
        private ActedByCaller $actors,
        private ViolationOwnRecord $own,
        private ViolationResources $resources,
    ) {}

    /**
     * Record it.
     *
     * @param  RecordViolationRequest  $request  What is recorded.
     * @param  Person  $personId  The person the path named, whose violation it is.
     * @return Violation|Refusal A refusal with code `ownRecord` for the caller's own, or a key's maker's;
     *                           `unknownReference` for a type retired or unknown, or a place unknown or outside
     *                           a limited caller's reach; `invalidArgument` for a moment later than now, or both an area and a tool.
     */
    public function __invoke(RecordViolationRequest $request, Person $personId): Violation|Refusal
    {
        $caller = Caller::of($request);
        $own = $this->own->refusal($caller, $personId->id, $personId->public_id);
        if ($own !== null) {
            return $own;
        }
        $recordedBy = $this->actors->of($caller);
        if ($recordedBy === null) {
            return StandardRefusals::noCredential();
        }
        $type = $request->violationType();
        if ($type === null || $type->retired_at !== null) {
            return new Refusal(RefusalCode::UnknownReference, 'Choose a violation type from the list.', 'The violation type is unknown or retired.', ['violationTypeId' => 'Choose a violation type from the list.']);
        }
        if ($request->occurredAt() > $this->violations->now()) {
            return StandardRefusals::invalidArgument(['occurredAt' => 'A violation happened now or earlier.'], 'The moment it happened is later than now.');
        }
        if ($request->placeTwice()) {
            return StandardRefusals::invalidArgument(['toolId' => 'Choose an area or a tool, not both.'], 'Both areaId and toolId were sent; a violation names one place at most.');
        }
        $place = $request->place();
        if ($request->placeUnknown() || ! $this->authorization->isAuthorizedForPlace($caller, Permission::MembersViolationCreate, $place)) {
            return self::placeRefused();
        }
        $violation = $this->violations->record($personId, $type, $request->occurredAt(), $request->text(), $place, $recordedBy);

        return $this->resources->one($violation);
    }

    /**
     * The refusal of a place unknown, or one outside a limited caller's reach, answered alike.
     */
    public static function placeRefused(): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, 'Choose a place you look after, or none.', 'The area or tool is unknown, or outside the areas the caller\'s holding reaches; a caller limited to an area names a place under it.', ['areaId' => 'Choose a place you look after.']);
    }
}

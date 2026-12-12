<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Violations;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Violations\ReadViolationNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Violations\Violation;
use App\Models\Violations\ViolationType;
use App\Services\Violations\ViolationAuthorization;
use App\Services\Violations\Violations;
use App\Services\Violations\ViolationTypes;
use App\Support\Api\Caller;

/**
 * Read where a violation stands in the list of violations (docs/design.md ADM-1, VIO-10): the violations before
 * and after it under the list's own filters, its place and the total, so a violation's page can step through the
 * list it was opened from. Each neighbor is named by its type and its person's name, as `Safety violation, <their
 * name>`. It is read as the list is, under the list's permission and the caller's reach, from the one query both
 * call. The violation the path names is refused as reading it refuses it.
 */
final readonly class ReadViolationNeighbors
{
    /**
     * @param  Violations  $violations  The list.
     * @param  ViolationAuthorization  $authorization  What a limited caller reaches.
     * @param  ViolationTypes  $types  The neighbors' types.
     */
    public function __construct(
        private Violations $violations,
        private ViolationAuthorization $authorization,
        private ViolationTypes $types,
    ) {}

    /**
     * The violation's place.
     *
     * @param  ReadViolationNeighborsRequest  $request  The list's filters.
     * @param  Violation  $violationId  The violation the path named.
     */
    public function __invoke(ReadViolationNeighborsRequest $request, Violation $violationId): ListNeighbors
    {
        $filters = $this->violations->filters($request->idOf('personId'), $request->idOf('violationTypeId'), $request->statuses(), $request->atThreshold(), $request->momentOf('occurredFrom'), $request->momentOf('occurredBefore'), $request->idOf('areaId'), $request->idOf('toolId'));
        $neighbors = $this->violations->neighbors($filters, $this->authorization->areaKeys(Caller::of($request), Permission::MembersViolationView), $violationId);
        $beside = array_values(array_filter([$neighbors->previous, $neighbors->next], static fn (mixed $one): bool => $one instanceof Violation));
        $types = $this->types->byKeys(array_map(static fn (Violation $violation): int => $violation->violation_type_id, $beside));
        $names = $this->violations->personNames(array_map(static fn (Violation $violation): int => $violation->person_id, $beside));

        return ListNeighbors::of($neighbors->map(static function (Violation $violation) use ($types, $names): ListNeighbor {
            $type = $types[$violation->violation_type_id] ?? null;

            return new ListNeighbor($violation->publicId(), ($type instanceof ViolationType ? $type->name : 'Violation').', '.($names[$violation->person_id] ?? ''));
        }));
    }
}

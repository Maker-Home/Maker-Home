<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Violations;

use App\Http\Requests\Violations\CreateViolationTypeRequest;
use App\Http\Resources\Violations\ViolationType;
use App\Services\Violations\ViolationTypes;
use App\Support\Refusal;

/**
 * Make a violation type (docs/design.md VIO-1), from the Violation types page's New violation type. The install
 * starts with none. The idempotency key is required, so a type sent twice is made once.
 */
final readonly class CreateViolationType
{
    /**
     * @param  ViolationTypes  $types  The types.
     */
    public function __construct(private ViolationTypes $types) {}

    /**
     * Make it.
     *
     * @param  CreateViolationTypeRequest  $request  Its fields.
     * @return ViolationType|Refusal A refusal with code `nameTaken` for a name another type not retired has, in any case.
     */
    public function __invoke(CreateViolationTypeRequest $request): ViolationType|Refusal
    {
        $fields = $request->fields();
        $type = $this->types->create((string) $fields->name, (int) $fields->points, (int) $fields->countsForDays, $fields);

        return $type instanceof Refusal ? $type : ViolationType::of($type);
    }
}

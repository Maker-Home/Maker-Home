<?php

declare(strict_types=1);

namespace App\Http\Requests\Violations;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of changing a violation type (docs/design.md VIO-1), retired or not: any of its fields, each left
 * out to keep it. An empty description or usual consequence clears it. Nothing recorded changes.
 */
#[Describes('Its new name: unique among the types not retired, in any case.', field: 'name')]
#[Describes('What the type covers. Null to clear it.', field: 'description')]
#[Describes('What a counting violation of it recorded from now adds to its person\'s points.', field: 'points')]
#[Describes('How many days a violation of it recorded from now counts.', field: 'countsForDays')]
#[Describes('Whether the person is told of a violation of it recorded from now.', field: 'personIsTold')]
#[Describes('What usually follows. Null to clear it.', field: 'usualConsequence')]
#[Example(['points' => 3])]
final class ChangeViolationTypeRequest extends ApiRequest
{
    use ViolationTypeRules;

    /**
     * The fields, each optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->typeRules('sometimes');
    }
}

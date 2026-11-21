<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Places\PlaceFields;
use App\Services\Memberships\PlanAccessLimits;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of setting the areas a plan grants (docs/design.md MEM-3): the areas' ids, sent whole.
 */
#[Describes('The areas a membership on the plan lets its people into, at most twenty-five, each once, sent whole; empty for every area. An area granted covers every area inside it and every tool in them, and lets the person through the areas above it on the way in. An id that is no area, or a retired area the plan does not grant already, is refused with unknownReference naming it.', field: 'areaIds')]
#[Describes('An area\'s id.', field: 'areaIds.*')]
#[Example(['areaIds' => ['Kq7mZx2NvR9tLb4WpY8sHd']])]
final class SetPlanAreasRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'areaIds' => ['present', 'list', 'max:'.PlanAccessLimits::MOST_AREAS],
            'areaIds.*' => ['required', 'string', PlaceFields::ID_PATTERN],
        ];
    }

    /**
     * The areas' ids as sent, in their order.
     *
     * @return list<string>
     */
    public function areaIds(): array
    {
        return array_values(array_map(static fn (mixed $id): string => (string) $id, (array) $this->validated('areaIds')));
    }
}

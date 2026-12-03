<?php

declare(strict_types=1);

namespace App\Http\Requests\Items;

use App\Enums\Items\UnitState;
use App\Support\Items\ItemUnitFilter;

/**
 * The filters of the list of an item's units (docs/design.md SVC-14), which its list and a unit's place in it
 * both take: the states, by their values with a comma between, and one place, matched exactly.
 */
trait ItemUnitListFields
{
    /** What the field `state` asks. */
    public const string STATE_WORDS = 'Only units that stand in one of these ways today, by their values with a comma between, as `overdue,toClear`. Left out for every unit.';

    /** What the field `location` asks. */
    public const string LOCATION_WORDS = 'Only units at exactly this place, as a unit\'s location reads. Left out for every place.';

    /**
     * The filters' rules.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        $state = '(?:'.implode('|', array_map(static fn (UnitState $state): string => $state->value, UnitState::cases())).')';

        return [
            'state' => ['sometimes', 'string', 'max:128', 'regex:/^'.$state.'(?:,'.$state.')*$/'],
            'location' => ['sometimes', 'string', 'min:1', 'max:'.ItemFields::LOCATION_LENGTH],
        ];
    }

    /**
     * What the list is kept to.
     */
    public function filter(): ItemUnitFilter
    {
        $state = $this->validated('state');
        $named = is_string($state) ? explode(',', $state) : [];
        $location = $this->validated('location');

        return new ItemUnitFilter(
            array_values(array_filter(UnitState::cases(), static fn (UnitState $case): bool => in_array($case->value, $named, true))),
            is_string($location) ? $location : null,
        );
    }
}

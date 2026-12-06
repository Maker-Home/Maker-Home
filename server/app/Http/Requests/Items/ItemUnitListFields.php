<?php

declare(strict_types=1);

namespace App\Http\Requests\Items;

use App\Enums\Items\UnitState;
use App\Http\Requests\RetiredFilter;
use App\Support\Items\ItemUnitFilter;

/**
 * The filters of the list of an item's units (docs/design.md SVC-14), which its list and a unit's place in it
 * both take: the states, by their values with a comma between, one place, matched exactly, and the retired
 * units apart.
 */
trait ItemUnitListFields
{
    /** What the field `state` asks. */
    public const string STATE_WORDS = 'Only units that stand in one of these ways today, by their values with a comma between, as `overdue,toClear`. Left out for every unit. A retired unit is asked by `retired`.';

    /** What the field `location` asks. */
    public const string LOCATION_WORDS = 'Only units at exactly this place, as a unit\'s location reads. Left out for every place.';

    /**
     * The filters' rules.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        $state = '(?:'.implode('|', array_map(static fn (UnitState $state): string => $state->value, self::filteredStates())).')';

        return [
            'state' => ['sometimes', 'string', 'max:128', 'regex:/^'.$state.'(?:,'.$state.')*$/'],
            'location' => ['sometimes', 'string', 'min:1', 'max:'.ItemFields::LOCATION_LENGTH],
            ...RetiredFilter::rules(),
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
            array_values(array_filter(self::filteredStates(), static fn (UnitState $case): bool => in_array($case->value, $named, true))),
            is_string($location) ? $location : null,
            RetiredFilter::of($this),
        );
    }

    /**
     * The states the filter `state` takes: every state but out of use, which the filter `retired` asks.
     *
     * @return list<UnitState>
     */
    private static function filteredStates(): array
    {
        return array_filter(UnitState::cases(), static fn (UnitState $state): bool => $state !== UnitState::OutOfUse);
    }
}

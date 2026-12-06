<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Enums\Catalogue\HardwareType;
use App\Enums\Hardware\HardwareState;
use App\Http\Requests\Places\PlaceFields;
use App\Http\Requests\RetiredFilter;
use App\Services\Hardware\HardwareListFilters;
use Illuminate\Validation\Rule;

/**
 * The fields that say which hardware the list of hardware keeps (docs/design.md HW-5, INT-14, ADM-1): only
 * hardware of one type, only hardware that stands in one of some states, only that of one area and every
 * area inside it, and only that located at one tool or area, each optional, as the list and a piece's place
 * in it both read them ({@see listFilters()}).
 */
trait HardwareListFields
{
    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        $state = '(?:'.implode('|', array_map(static fn (HardwareState $state): string => $state->value, self::filteredStates())).')';

        return [
            'type' => ['sometimes', Rule::enum(HardwareType::class)],
            'state' => ['sometimes', 'string', 'max:128', 'regex:/^'.$state.'(?:,'.$state.')*$/'],
            'areaId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
            'locationId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
            ...RetiredFilter::rules(),
        ];
    }

    /**
     * The filters sent, as the list and a piece's place in it both take them: the states each once, in the
     * order of the states.
     */
    public function listFilters(): HardwareListFilters
    {
        $type = $this->validated('type');
        $states = $this->validated('state');
        $named = is_string($states) ? explode(',', $states) : [];
        $areaId = $this->validated('areaId');
        $locationId = $this->validated('locationId');

        return new HardwareListFilters(
            is_string($type) ? HardwareType::from($type) : null,
            array_values(array_filter(self::filteredStates(), static fn (HardwareState $state): bool => in_array($state->value, $named, true))),
            is_string($areaId) ? $areaId : null,
            is_string($locationId) ? $locationId : null,
            RetiredFilter::of($this),
        );
    }

    /**
     * The states the filter `state` takes: every state but retired, which the filter `retired` asks.
     *
     * @return list<HardwareState>
     */
    private static function filteredStates(): array
    {
        return array_filter(HardwareState::cases(), static fn (HardwareState $state): bool => $state !== HardwareState::Retired);
    }
}

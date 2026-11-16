<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Enums\Catalogue\HardwareKind;
use App\Enums\Hardware\HardwareState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\Shops\PlaceFields;
use App\Support\Contract\Describes;
use Illuminate\Validation\Rule;

/**
 * The input of listing the hardware (docs/design.md D38, INT-14, HW-5): only hardware of one type, only
 * hardware that stands in one of some states, only that of one shop, only that located at one tool or
 * area, each if wanted, and the page.
 */
#[Describes('Only hardware of this type.', field: 'kind')]
#[Describes('Only hardware that stands in one of these states now, by their values with a comma between, as `online,offline`. Left out for every state.', field: 'state')]
#[Describes('Only hardware whose shop is this one, by its id: its location\'s shop, or the one it was added for where it is located nowhere.', field: 'shopId')]
#[Describes('Only hardware located at this tool or area, by its id.', field: 'locationId')]
final class ListHardwareRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        $state = '(?:'.implode('|', array_map(static fn (HardwareState $state): string => $state->value, HardwareState::cases())).')';

        return [
            'kind' => ['sometimes', Rule::enum(HardwareKind::class)],
            'state' => ['sometimes', 'string', 'max:128', 'regex:/^'.$state.'(?:,'.$state.')*$/'],
            'shopId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
            'locationId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only hardware of this type; null for every type.
     */
    public function kind(): ?HardwareKind
    {
        $kind = $this->validated('kind');

        return is_string($kind) ? HardwareKind::from($kind) : null;
    }

    /**
     * The shop asked for; null for any.
     */
    public function shopId(): ?string
    {
        $id = $this->validated('shopId');

        return is_string($id) ? $id : null;
    }

    /**
     * The tool or area asked for; null for any.
     */
    public function locationId(): ?string
    {
        $id = $this->validated('locationId');

        return is_string($id) ? $id : null;
    }

    /**
     * The states asked for, each once, in the order of the states; none for every state.
     *
     * @return list<HardwareState>
     */
    public function states(): array
    {
        $states = $this->validated('state');
        if (! is_string($states)) {
            return [];
        }
        $named = explode(',', $states);

        return array_values(array_filter(HardwareState::cases(), static fn (HardwareState $state): bool => in_array($state->value, $named, true)));
    }
}

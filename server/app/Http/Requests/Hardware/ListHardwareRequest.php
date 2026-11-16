<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Enums\Catalogue\HardwareKind;
use App\Enums\Hardware\HardwareState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use Illuminate\Validation\Rule;

/**
 * The input of listing the hardware (docs/design.md D38, INT-14): only hardware of one type, only
 * hardware that stands in one of some states, each if wanted, and the page.
 */
#[Describes('Only hardware of this type.', field: 'kind')]
#[Describes('Only hardware that stands in one of these states now, by their values with a comma between, as `online,offline`. Left out for every state.', field: 'state')]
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

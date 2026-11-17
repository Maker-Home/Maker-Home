<?php

declare(strict_types=1);

namespace App\Http\Requests\Items;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of adding a unit to an extra item (docs/design.md SVC-1): its number and where it is.
 */
#[Describes('The number it is known by, its own within the service among the units not retired, compared without regard to case: letters and digits, with spaces, dots and dashes inside it.', field: 'number')]
#[Describes('Where it is, as a person finds it.', field: 'location')]
#[Example(['number' => 'T-12', 'location' => 'The tote rack, second shelf'])]
final class AddItemUnitRequest extends ApiRequest
{
    /**
     * The fields, both required.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'number' => ['required', 'string', ItemFields::NUMBER_PATTERN],
            'location' => ['required', 'string', 'min:1', 'max:'.ItemFields::LOCATION_LENGTH],
        ];
    }

    /**
     * The number.
     */
    public function number(): string
    {
        return (string) $this->validated('number');
    }

    /**
     * Where it is.
     */
    public function location(): string
    {
        return (string) $this->validated('location');
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Requests\Services;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use Illuminate\Validation\Validator;

/**
 * The input of changing a unit of an extra service (docs/design.md SVC-1): its number or where it is. Only
 * the fields sent are changed, and a change that sends none is refused.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
#[Describes('The number it is known by, its own within the service among the units not retired, compared without regard to case: letters and digits, with spaces, dots and dashes inside it.', field: 'number')]
#[Describes('Where it is now, as a person finds it; a unit is always somewhere.', field: 'location', checkedBeyondRules: true)]
final class ChangeServiceUnitRequest extends ApiRequest
{
    /**
     * The fields, each optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'number' => ['sometimes', 'string', ServiceFields::NUMBER_PATTERN],
            'location' => ['sometimes', 'string', 'min:1', 'max:'.ServiceFields::LOCATION_LENGTH],
        ];
    }

    /**
     * The checks the rules cannot state: where it is, when sent, is not empty.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['location' => ServiceFields::notEmpty($this->input('location') === '', 'location', 'A unit is somewhere.')];
    }

    /**
     * The new number; null when not sent.
     */
    public function number(): ?string
    {
        $number = $this->validated('number');

        return is_string($number) ? $number : null;
    }

    /**
     * Where it is now; null when not sent.
     */
    public function location(): ?string
    {
        $location = $this->validated('location');

        return is_string($location) ? $location : null;
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Enums\Hardware\HardwareLocationType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Places\PlaceFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\IdTypedBy;
use Illuminate\Validation\Rule;

/**
 * The input of locating a piece of hardware (docs/design.md HW-5): the type of place and its id.
 */
#[Describes('What type of place it goes to, one its hardware type allows (`locationTypes` of `x-catalogues.hardwareTypes`).', field: 'type')]
#[Describes('The id of that tool or area, which the caller must reach as well as the hardware.', field: 'id')]
#[Example(['type' => 'tool', 'id' => 'Kq7mZx2NvR9tLb4WpY8sHd'])]
#[IdTypedBy('id', 'type')]
final class SetHardwareLocationRequest extends ApiRequest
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
            'type' => ['required', Rule::enum(HardwareLocationType::class)],
            'id' => ['required', 'string', PlaceFields::ID_PATTERN],
        ];
    }

    /**
     * The type of place.
     */
    public function type(): HardwareLocationType
    {
        return HardwareLocationType::from((string) $this->validated('type'));
    }

    /**
     * The place's id.
     */
    public function id(): string
    {
        return (string) $this->validated('id');
    }
}

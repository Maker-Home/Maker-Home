<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Enums\Catalogue\HardwareType;
use App\Enums\Hardware\HardwareLocationType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Places\PlaceFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Hardware\HardwareFields;
use Illuminate\Validation\Rule;

/**
 * The input of adding a piece of hardware (docs/design.md D38, R586, HW-5): what it is called, its type,
 * and where it is located and the area it is added for, each if wanted.
 */
#[Describes('What the hardware is called, as people there know it.', field: 'name')]
#[Describes('Its type, which says what its key may do and where it may be located. It is not changed afterwards.', field: 'type')]
#[Describes('Where it is located, a tool or an area its type allows, which the caller must reach. Left out for nowhere.', field: 'location')]
#[Describes('What type of place it is located at.', field: 'location.type')]
#[Describes('The id of that tool or area.', field: 'location.id')]
#[Describes('The area it is added for, by its id, which the caller must reach: for hardware located nowhere, the area whose steward looks after it. Left out for its location\'s area where it has one, or for none, which makes it a system admin\'s alone.', field: 'areaId')]
#[Example(['name' => 'Laser 1', 'type' => 'reader', 'location' => ['type' => 'tool', 'id' => 'Kq7mZx2NvR9tLb4WpY8sHd']])]
final class AddHardwareRequest extends ApiRequest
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
            'name' => ['required', 'string', 'min:1', 'max:'.HardwareFields::NAME_LENGTH],
            'type' => ['required', Rule::enum(HardwareType::class)],
            'location' => ['sometimes', 'array', 'min:1'],
            'location.type' => ['required_with:location', Rule::enum(HardwareLocationType::class)],
            'location.id' => ['required_with:location', 'string', PlaceFields::ID_PATTERN],
            'areaId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
        ];
    }

    /**
     * The name, as sent.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }

    /**
     * The type of place it is located at; null for nowhere.
     */
    public function locationType(): ?HardwareLocationType
    {
        $type = $this->validated('location.type');

        return is_string($type) ? HardwareLocationType::from($type) : null;
    }

    /**
     * The id of the place it is located at; null for nowhere.
     */
    public function locationId(): ?string
    {
        $id = $this->validated('location.id');

        return is_string($id) ? $id : null;
    }

    /**
     * The area it is added for; null where none is named.
     */
    public function areaId(): ?string
    {
        $id = $this->validated('areaId');

        return is_string($id) ? $id : null;
    }

    /**
     * The type.
     */
    public function type(): HardwareType
    {
        return HardwareType::from((string) $this->validated('type'));
    }
}

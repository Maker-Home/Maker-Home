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
 * The input of adding a piece of hardware (docs/design.md D38, R586, HW-5, P6): what it is called, its
 * type, and where it is located, if wanted. The area it belongs to is not sent: it follows from where it
 * is located.
 */
#[Describes('What the hardware is called, as people there know it.', field: 'name')]
#[Describes('Its type, which says what its key may do and where it may be located. It is not changed afterwards.', field: 'type')]
#[Describes('Where it is located, a tool or an area its type allows, which the caller must reach. The area it belongs to follows from it: the area itself, or the tool\'s area. Left out for nowhere, which makes it a system admin\'s alone.', field: 'location')]
#[Describes('What type of place it is located at.', field: 'location.type')]
#[Describes('The id of that tool or area.', field: 'location.id')]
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
     * The type.
     */
    public function type(): HardwareType
    {
        return HardwareType::from((string) $this->validated('type'));
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Hardware\HardwareLocationType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Places\PlaceFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Hardware\HardwareFields;
use Illuminate\Validation\Rule;

/**
 * The input of adding a piece of hardware (docs/design.md D38, R586, HW-5, P6, ACC-24): what it is called, its
 * type, where it is located, if wanted, and the types of credential it reads, if chosen. The area it belongs to is not sent: it follows from where it
 * is located.
 */
#[Describes('What the hardware is called, as people there know it.', field: 'name')]
#[Describes('Its type, which says what its key may do and where it may be located. It is not changed afterwards.', field: 'type')]
#[Describes('Where it is located, a tool or an area its type allows, which the caller must reach. The area it belongs to follows from it: the area itself, or the tool\'s area. Left out for nowhere, which makes it a system admin\'s alone.', field: 'location')]
#[Describes('What type of place it is located at.', field: 'location.type')]
#[Describes('The id of that tool or area.', field: 'location.id')]
#[Describes('The types of credential it reads, one or more, each once: what its maker says it reads. A credential of another type shown to it is answered as one that belongs to nobody. Left out for what its type starts from, which for a reader is every type but the access card.', field: 'credentialTypes')]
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
            ...HardwareFields::credentialTypesRules('sometimes'),
        ];
    }

    /**
     * The types of credential it reads, as sent; null where they were left out.
     *
     * @return ?list<AccessCredentialType>
     */
    public function credentialTypes(): ?array
    {
        $types = $this->validated(HardwareFields::CREDENTIAL_TYPES);

        return HardwareFields::credentialTypes(is_array($types) ? $types : null);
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

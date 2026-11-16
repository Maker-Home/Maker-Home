<?php

declare(strict_types=1);

namespace App\Http\Requests\Areas;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Shops\PlaceFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;

/**
 * The input of making an area (docs/design.md ACC-29): its name, the shop it belongs to if wanted, and
 * whether it is an outside door of the building.
 */
#[Describes('What the organization calls the room, the door or the zone, as its members know it.', field: 'name')]
#[Describes('The shop it belongs to, by its id. Left out or null for none, which makes it a system admin\'s alone; a shop steward names their own shop.', field: 'shopId')]
#[Describes('Whether it is an outside door of the building, where a scan allowed puts a person in the building.', field: 'outsideDoor')]
#[InputDefault('outsideDoor', false)]
#[Example(['name' => 'Front door', 'outsideDoor' => true])]
final class CreateAreaRequest extends ApiRequest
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
            'name' => ['required', ...PlaceFields::NAME_RULES],
            'shopId' => ['sometimes', 'nullable', 'string', PlaceFields::ID_PATTERN],
            'outsideDoor' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * The name asked for.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }

    /**
     * The shop asked for; null for none.
     */
    public function shopId(): ?string
    {
        $id = $this->validated('shopId');

        return is_string($id) ? $id : null;
    }

    /**
     * Whether it is an outside door.
     */
    public function outsideDoor(): bool
    {
        return $this->validated('outsideDoor', InputDefault::of(self::class, 'outsideDoor')) === true;
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Requests\Areas;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Places\PlaceFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\People\PostalAddress;

/**
 * The input of making an area (ACC-29): its name, the area it goes inside if wanted,
 * and its own address if wanted.
 */
#[NamedInput('address', 'postalAddressInput')]
#[Describes('What the organization calls the site, the building, the shop or the room, as its members know it.', field: 'name')]
#[Describes('The area it goes inside, by its id, which the caller must reach too. Left out or null for the top, where it is a building or a site, which only a caller who holds the permission for every area makes.', field: 'parentId')]
#[Describes('Its own address. Left out or null for none, when it takes the address of the nearest area above that has one.', field: 'address')]
#[Describes('An ISO 3166 two-letter country code.', field: 'address.country')]
#[Example(['name' => 'Wood shop'])]
#[Describes('One to three lines.', field: 'address.lines')]
#[Describes('The city or town.', field: 'address.city')]
#[Describes('The state, county or province.', field: 'address.region')]
#[Describes('The postal code.', field: 'address.postalCode')]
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
            'parentId' => ['sometimes', 'nullable', 'string', PlaceFields::ID_PATTERN],
            ...PlaceFields::addressRules(),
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
     * The area it goes inside; null for the top.
     */
    public function parentId(): ?string
    {
        $id = $this->validated('parentId');

        return is_string($id) ? $id : null;
    }

    /**
     * Its own address; null for none.
     */
    public function address(): ?PostalAddress
    {
        $sent = $this->validated('address');

        return PlaceFields::addressOf(is_array($sent) ? $sent : null);
    }
}

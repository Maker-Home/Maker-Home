<?php

declare(strict_types=1);

namespace App\Http\Requests\Areas;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Places\PlaceFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use App\Support\People\PostalAddress;
use Illuminate\Validation\Validator;

/**
 * The input of changing an area (ACC-29): any of its name, the area it is inside and
 * its own address.
 */
#[MinimumFields(1)]
#[NamedInput('address', 'postalAddressInput')]
#[Describes('Only the properties sent are changed.')]
#[Describes('What the area is called; an area always has a name.', field: 'name', checkedBeyondRules: true)]
#[Describes('The area it now goes inside, by its id, which the caller must reach too; null for the top, where it is a building or a site, which only a caller who holds the permission for every area chooses.', field: 'parentId')]
#[Describes('Its own address; null clears it, so it takes the address of the nearest area above that has one.', field: 'address')]
#[Describes('An ISO 3166 two-letter country code.', field: 'address.country')]
#[Example(['name' => 'Wood shop', 'parentId' => '3Zk2wQvT'])]
#[Describes('One to three lines.', field: 'address.lines')]
#[Describes('The city or town.', field: 'address.city')]
#[Describes('The state, county or province.', field: 'address.region')]
#[Describes('The postal code.', field: 'address.postalCode')]
final class ChangeAreaRequest extends ApiRequest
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
            'name' => ['sometimes', ...PlaceFields::NAME_RULES],
            'parentId' => ['sometimes', 'nullable', 'string', PlaceFields::ID_PATTERN],
            ...PlaceFields::addressRules(),
        ];
    }

    /**
     * The checks the rules cannot state: a name sent is not empty.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['name' => function (Validator $validator): void {
            if ($this->input('name') === '') {
                $validator->errors()->add('name', 'An area has a name.');
            }
        }];
    }

    /**
     * The new name; null when not sent.
     */
    public function name(): ?string
    {
        $name = $this->validated('name');

        return is_string($name) ? $name : null;
    }

    /**
     * Whether the area it is inside is sent, to an area or to the top.
     */
    public function changesParent(): bool
    {
        return array_key_exists('parentId', $this->validated());
    }

    /**
     * The new parent; null for the top, or when not sent.
     */
    public function parentId(): ?string
    {
        $id = $this->validated('parentId');

        return is_string($id) ? $id : null;
    }

    /**
     * Whether its own address is sent, to an address or to none.
     */
    public function changesAddress(): bool
    {
        return array_key_exists('address', $this->validated());
    }

    /**
     * The new address; null to clear it, or when not sent.
     */
    public function address(): ?PostalAddress
    {
        $sent = $this->validated('address');

        return PlaceFields::addressOf(is_array($sent) ? $sent : null);
    }
}

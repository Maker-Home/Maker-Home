<?php

declare(strict_types=1);

namespace App\Http\Requests\Areas;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Shops\PlaceFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;
use Illuminate\Validation\Validator;

/**
 * The input of changing an area (docs/design.md ACC-29): any of its name, its shop and whether it is an
 * outside door.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
#[Describes('What the area is called; an area always has a name.', field: 'name', checkedBeyondRules: true)]
#[Describes('The shop it now belongs to, by its id, which the caller must reach too; null for none, which makes it a system admin\'s alone.', field: 'shopId')]
#[Describes('Whether it is now an outside door of the building.', field: 'outsideDoor')]
#[Example(['name' => 'Back door', 'outsideDoor' => true])]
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
            'shopId' => ['sometimes', 'nullable', 'string', PlaceFields::ID_PATTERN],
            'outsideDoor' => ['sometimes', 'boolean:strict'],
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
     * Whether the shop is sent, to a shop or to none.
     */
    public function changesShop(): bool
    {
        return array_key_exists('shopId', $this->validated());
    }

    /**
     * The new shop; null for none, or when not sent.
     */
    public function shopId(): ?string
    {
        $id = $this->validated('shopId');

        return is_string($id) ? $id : null;
    }

    /**
     * Whether it is now an outside door; null when not sent.
     */
    public function outsideDoor(): ?bool
    {
        $value = $this->validated('outsideDoor');

        return is_bool($value) ? $value : null;
    }
}

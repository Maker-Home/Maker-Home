<?php

declare(strict_types=1);

namespace App\Http\Requests\Shops;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of renaming a shop (docs/design.md ACC-29): its new name, and nothing else.
 */
#[Describes('What the organization calls the shop, as its members know it.', field: 'name')]
#[Example(['name' => 'Woodworking'])]
final class ChangeShopRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['name' => ['required', ...PlaceFields::NAME_RULES]];
    }

    /**
     * The new name.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }
}

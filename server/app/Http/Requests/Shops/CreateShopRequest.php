<?php

declare(strict_types=1);

namespace App\Http\Requests\Shops;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of making a shop (docs/design.md ACC-29): its name, and nothing else.
 */
#[Describes('What the organization calls the shop, as its members know it.', field: 'name')]
#[Example(['name' => 'Wood shop'])]
final class CreateShopRequest extends ApiRequest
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
     * The name asked for.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }
}

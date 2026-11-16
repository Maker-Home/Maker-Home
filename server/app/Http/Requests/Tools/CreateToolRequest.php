<?php

declare(strict_types=1);

namespace App\Http\Requests\Tools;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Shops\PlaceFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of making a tool (docs/design.md ACC-29): its name, and the shop it belongs to and the area
 * it stands in, each if wanted.
 */
#[Describes('What the organization calls the tool, as its members know it.', field: 'name')]
#[Describes('The shop it belongs to, by its id. Left out or null for none, which makes it a system admin\'s alone; a shop steward names their own shop.', field: 'shopId')]
#[Describes('The area it stands in, by its id. Left out or null for none.', field: 'areaId')]
#[Example(['name' => 'Laser cutter', 'shopId' => 'Kq7mZx2NvR9tLb4WpY8sHd'])]
final class CreateToolRequest extends ApiRequest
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
            'areaId' => ['sometimes', 'nullable', 'string', PlaceFields::ID_PATTERN],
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
     * The area asked for; null for none.
     */
    public function areaId(): ?string
    {
        $id = $this->validated('areaId');

        return is_string($id) ? $id : null;
    }
}

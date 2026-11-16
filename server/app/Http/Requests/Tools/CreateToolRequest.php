<?php

declare(strict_types=1);

namespace App\Http\Requests\Tools;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Places\PlaceFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of making a tool (docs/design.md ACC-29, D284): its name, and the area it belongs to if
 * wanted.
 */
#[Describes('What the organization calls the tool, as its members know it.', field: 'name')]
#[Describes('The area it belongs to, by its id, which the caller must reach. Left out or null for none, which makes it a system admin\'s alone; an area\'s steward names their own area or one inside it.', field: 'areaId')]
#[Example(['name' => 'Laser cutter', 'areaId' => 'Kq7mZx2NvR9tLb4WpY8sHd'])]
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
     * The area asked for; null for none.
     */
    public function areaId(): ?string
    {
        $id = $this->validated('areaId');

        return is_string($id) ? $id : null;
    }
}

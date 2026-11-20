<?php

declare(strict_types=1);

namespace App\Http\Requests\Areas;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Places\PlaceFields;
use App\Support\Contract\Describes;

/**
 * The input of retiring an area (docs/design.md ACC-29): the area that takes what is inside it, where
 * anything is.
 */
#[Describes('The area that takes the areas, the tools and the hardware inside this one, by its id, which the caller must manage too. Needed where anything that is not retired is inside; never the area itself or an area inside it.', field: 'moveTo')]
final class RetireAreaRequest extends ApiRequest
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
            'moveTo' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
        ];
    }

    /**
     * The area that takes what is inside; null where none was sent.
     */
    public function moveTo(): ?string
    {
        $id = $this->validated('moveTo');

        return is_string($id) ? $id : null;
    }
}

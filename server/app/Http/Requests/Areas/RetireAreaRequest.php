<?php

declare(strict_types=1);

namespace App\Http\Requests\Areas;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Places\PlaceFields;
use App\Support\Contract\Describes;
use App\Support\Contract\QueryBoolean;

/**
 * The input of retiring an area (docs/design.md ACC-29, EVT-25): the area that takes what uses it, where
 * anything does, and whether a session moved there is saved although the area is held at its time.
 */
#[Describes('The area that takes what uses this one, by its id, which the caller must manage too: the areas, the tools and the hardware inside it, the coming sessions held in it, the coming sessions and the programs whose access opens it, and the certifications that belong to it. Needed where any of these is there; never the area itself or an area inside it. The age lines alone never need it.', field: 'moveTo')]
#[Describes('`true` to move a coming session to the area that takes it although it is at a time another session holds that area: the double booking stands. Left out or `false`, that is answered with areaClash and nothing moves.', field: 'allowDoubleBooking')]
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
            'allowDoubleBooking' => ['sometimes', new QueryBoolean],
        ];
    }

    /**
     * The area that takes what uses it; null where none was sent.
     */
    public function moveTo(): ?string
    {
        $id = $this->validated('moveTo');

        return is_string($id) ? $id : null;
    }

    /**
     * Whether a double booking at the area that takes a session is saved.
     */
    public function allowDoubleBooking(): bool
    {
        $value = $this->validated('allowDoubleBooking');

        return $value === true || $value === 'true';
    }
}

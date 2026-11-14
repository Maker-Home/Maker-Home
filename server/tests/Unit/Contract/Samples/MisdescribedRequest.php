<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\InputDefault;

/**
 * A form request whose descriptions are out of place: one of a field its rules do not declare, one of a
 * key inside the input its rules do not declare, a field described twice, a body described twice, a
 * description that says nothing, and defaults of a field it does not declare and of another type.
 */
#[Describes('Nothing is called this.', field: 'nothing')]
#[Describes('The room.', field: 'place.room')]
#[Describes('The seat.', field: 'place.seat')]
#[Describes('Its title.', field: 'title')]
#[Describes('Its title again.', field: 'title')]
#[Describes('A body.')]
#[Describes('A body again.')]
#[Describes(' ', field: 'place')]
#[InputDefault('nothing', true)]
#[InputDefault('title', 5)]
final class MisdescribedRequest extends ApiRequest
{
    /**
     * A title, and a place with its room.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'string', 'max:100'],
            'place' => ['sometimes', 'array', 'min:1'],
            'place.room' => ['required_with:place', 'string', 'max:40'],
        ];
    }
}

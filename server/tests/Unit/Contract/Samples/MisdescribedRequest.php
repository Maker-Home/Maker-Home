<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * A form request whose descriptions are out of place: one of a field its rules do not declare, one of a
 * field below the top, a field described twice, a body described twice and a description that says
 * nothing.
 */
#[Describes('Nothing is called this.', field: 'nothing')]
#[Describes('The room.', field: 'place.room')]
#[Describes('Its title.', field: 'title')]
#[Describes('Its title again.', field: 'title')]
#[Describes('A body.')]
#[Describes('A body again.')]
#[Describes(' ', field: 'place')]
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

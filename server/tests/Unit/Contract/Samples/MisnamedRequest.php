<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\NamedInput;

/**
 * A form request whose named inputs are out of place: text named as an object, and two objects of
 * different fields under one name.
 */
#[NamedInput('title', 'sketchTitleInput')]
#[NamedInput('place', 'sketchPlaceInput')]
#[NamedInput('spot', 'sketchPlaceInput')]
final class MisnamedRequest extends ApiRequest
{
    /**
     * A title, a place with its room, and a spot with its shelf.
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
            'spot' => ['sometimes', 'array', 'min:1'],
            'spot.shelf' => ['required_with:spot', 'string', 'max:40'],
        ];
    }
}

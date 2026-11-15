<?php

declare(strict_types=1);

namespace App\Http\Requests\Rooms;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of making a room (docs/design.md EVT-25): its name, and nothing else.
 */
#[Describes('Its name, whatever the organization calls the place.', field: 'name')]
#[Example(['name' => 'Room one'])]
final class CreateRoomRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['name' => RoomName::RULES];
    }

    /**
     * The name asked for.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }
}

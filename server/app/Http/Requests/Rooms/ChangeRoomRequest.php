<?php

declare(strict_types=1);

namespace App\Http\Requests\Rooms;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of renaming a room (docs/design.md EVT-25): its new name, and nothing else.
 */
#[Describes('Its new name. The events that name the room show it from now on, a retired room\'s included.', field: 'name')]
#[Example(['name' => 'Room two'])]
final class ChangeRoomRequest extends ApiRequest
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

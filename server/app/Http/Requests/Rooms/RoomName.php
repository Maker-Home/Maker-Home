<?php

declare(strict_types=1);

namespace App\Http\Requests\Rooms;

/**
 * The rule the rooms tag's form requests share (docs/design.md EVT-25): how a room's name is sent.
 */
final class RoomName
{
    /** The rules of a room's name: text of one character or more, up to 200. */
    public const array RULES = ['required', 'string', 'min:1', 'max:200'];
}

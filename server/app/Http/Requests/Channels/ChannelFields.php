<?php

declare(strict_types=1);

namespace App\Http\Requests\Channels;

use App\Contracts\Capabilities\MessagePlace;

/**
 * What the channels part's form requests share (docs/design.md SLK-4): the shape of an id here, of a
 * channel's id at a chat service, and of a channel's name.
 */
final class ChannelFields
{
    /** What an id of this system's is: a plugin's, a plan's or a role's. */
    public const string ID_PATTERN = 'regex:/^[0-9A-Za-z]{22}$/';

    /** What a channel's id at a chat service is, as the interface has it. */
    public const string PLACE_PATTERN = 'regex:'.MessagePlace::ID;

    /** The longest name of a channel. */
    public const int NAME_MAX = MessagePlace::NAME_MOST;

    /** One line of text with no control character. */
    public const string LINE_PATTERN = 'regex:/^[^\x00-\x1F\x7F]*$/';

    /** The longest cursor of the list of chat channels, which carries a chat service's own. */
    public const int CURSOR_MAX = 2048;
}

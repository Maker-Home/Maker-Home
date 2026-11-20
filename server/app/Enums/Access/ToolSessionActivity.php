<?php

declare(strict_types=1);

namespace App\Enums\Access;

/**
 * What a line of the type `toolSession` in a person's activity says (docs/design.md ADM-2, ACC-9): a
 * session of theirs at a tool, still open or ended.
 */
enum ToolSessionActivity: string
{
    /** The session is open: the tool is on for the person. */
    case Open = 'open';

    /** The session ended, with its reason. */
    case Ended = 'ended';
}

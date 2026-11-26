<?php

declare(strict_types=1);

namespace App\Enums\Feedback;

/**
 * What a feedback report is (docs/design.md ADM-19): the type the person picked in the Feedback panel. The
 * server keeps its own list of the types it takes, and a report of any other is refused.
 */
enum FeedbackType: string
{
    /** Something does not work as it should. */
    case Bug = 'bug';

    /** Something the person would like the system to do. */
    case Feature = 'feature';

    /** Anything else the person wants to say. */
    case Message = 'message';
}

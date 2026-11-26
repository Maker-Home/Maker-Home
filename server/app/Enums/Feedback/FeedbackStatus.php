<?php

declare(strict_types=1);

namespace App\Enums\Feedback;

/**
 * Where a feedback report stands (docs/design.md ADM-19): new, or how it was closed. Worked out from how it
 * was closed, never stored apart.
 */
enum FeedbackStatus: string
{
    /** It waits for an admin to read it. */
    case New = 'new';

    /** It was closed as done. */
    case Done = 'done';

    /** It was closed as declined. */
    case Declined = 'declined';

    /**
     * The status of a report closed as given, or of one not closed.
     *
     * @param  ?FeedbackClose  $close  How it was closed; null while it is new.
     */
    public static function of(?FeedbackClose $close): self
    {
        return $close === null ? self::New : self::from($close->value);
    }
}

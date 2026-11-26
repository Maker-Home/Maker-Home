<?php

declare(strict_types=1);

namespace App\Enums\Feedback;

/**
 * How a feedback report was closed (docs/design.md ADM-19): done or declined. A report that is not closed is
 * new.
 */
enum FeedbackClose: string
{
    /** What it asked for was done, or it was answered. */
    case Done = 'done';

    /** It will not be acted on. */
    case Declined = 'declined';
}

<?php

declare(strict_types=1);

namespace App\Enums\SessionReviews;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of the read of what a program's reviews say (API-25, EVT-47): what a caller may ask for by name in
 * `include`, answered beside it under `included`.
 *
 * Each is the first page of a list that has an operation of its own, which goes on from the page's `nextCursor`.
 */
enum SessionReviewSummaryInclude: string implements RecordIncludeName
{
    /** Each session with a review asked, newest first, with its counts, and its figures and words where enough were answered, ten to a page, as listProgramReviewedSessions lists them. */
    case Sessions = 'sessions';

    /**
     * The read of what a program's reviews say.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readProgramReviewSummary';
    }
}

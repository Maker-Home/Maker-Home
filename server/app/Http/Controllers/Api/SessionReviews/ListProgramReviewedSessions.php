<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionReviews;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\SessionReviews\SessionReviewSummarySession;
use App\Models\Programs\Program;
use App\Services\SessionReviews\ReviewedSessionsInclude;
use App\Support\Api\Page;
use App\Support\Programs\ProgramForAudience;
use App\Support\Refusal;

/**
 * List the sessions of a program with a review asked (EVT-47), newest first, naming nobody: how many reviews each
 * asked and how many were answered, and, where at least the organization's fewest were answered, its figures and
 * words, and its pictures. For the program's instructors and an admin who views every review. The read of what the
 * program's reviews say gives the first page as an include, and its page goes on from its cursor.
 */
final readonly class ListProgramReviewedSessions
{
    /**
     * @param  ReviewedSessionsInclude  $sessions  The reviewed sessions, paged as the program's include pages them.
     */
    public function __construct(private ReviewedSessionsInclude $sessions) {}

    /**
     * One page of the reviewed sessions.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Program|ProgramForAudience  $programId  The program the path named.
     * @return Page<SessionReviewSummarySession>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Program|ProgramForAudience $programId): Page|Refusal
    {
        return $this->sessions->page(ProgramForAudience::programOf($programId), $request->page());
    }
}

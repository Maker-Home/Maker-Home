<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionReviews;

use App\Http\Resources\SessionReviews\SessionReviewSummary;
use App\Models\Programs\Program;
use App\Services\SessionReviews\SessionReviewSummaries;
use App\Support\Programs\ProgramForAudience;

/**
 * Read what the reviews of a program's sessions say, naming nobody (docs/design.md EVT-47): the summary on the
 * program's page in the portal for its instructors, and for an admin who views every review. It merges every
 * session's reviews, so it is a read of its own. A session under the organization's fewest answered reviews
 * gives its counts alone.
 */
final readonly class ReadProgramReviewSummary
{
    /**
     * @param  SessionReviewSummaries  $summaries  The summary.
     */
    public function __construct(private SessionReviewSummaries $summaries) {}

    /**
     * The summary.
     *
     * @param  Program|ProgramForAudience  $programId  The program the path names.
     */
    public function __invoke(Program|ProgramForAudience $programId): SessionReviewSummary
    {
        return $this->summaries->of(ProgramForAudience::programOf($programId));
    }
}

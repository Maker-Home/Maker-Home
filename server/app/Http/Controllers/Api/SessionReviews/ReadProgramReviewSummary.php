<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionReviews;

use App\Http\Requests\SessionReviews\ReadProgramReviewSummaryRequest;
use App\Http\Resources\SessionReviews\SessionReviewSummary;
use App\Models\Programs\Program;
use App\Services\Includes\IncludeReader;
use App\Services\SessionReviews\SessionReviewSummaries;
use App\Support\Api\Caller;
use App\Support\Programs\ProgramForAudience;

/**
 * Read what the reviews of a program's sessions say, naming nobody (EVT-47): for the program's instructors,
 * and for an admin who views every review. It merges every session's reviews, so it is a read of its own. A
 * session under the organization's fewest answered reviews gives its counts alone.
 *
 * A caller names in `include` what to give beside it (API-25): each session with a review asked, the first page of
 * listProgramReviewedSessions. The answer then carries `included`, `includable` and `includeWaiting`; without
 * `include` the summary alone is answered.
 */
final readonly class ReadProgramReviewSummary
{
    /**
     * @param  SessionReviewSummaries  $summaries  The summary.
     * @param  IncludeReader  $includes  Gives the includes named.
     */
    public function __construct(
        private SessionReviewSummaries $summaries,
        private IncludeReader $includes,
    ) {}

    /**
     * The summary.
     *
     * @param  ReadProgramReviewSummaryRequest  $request  The includes named, and the caller.
     * @param  Program|ProgramForAudience  $programId  The program the path names.
     */
    public function __invoke(ReadProgramReviewSummaryRequest $request, Program|ProgramForAudience $programId): SessionReviewSummary
    {
        $program = ProgramForAudience::programOf($programId);
        $answer = $this->summaries->of($program);

        return $request->sentInclude() ? $answer->withIncluded($this->includes->read(Caller::of($request), $program, $program->publicId(), $request->includes())) : $answer;
    }
}

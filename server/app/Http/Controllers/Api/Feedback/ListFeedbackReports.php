<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Feedback;

use App\Http\Requests\Feedback\ListFeedbackReportsRequest;
use App\Http\Resources\Feedback\FeedbackReportList;
use App\Services\Feedback\FeedbackReportReader;
use App\Services\Feedback\FeedbackReportResources;
use App\Support\Refusal;

/**
 * List the feedback reports (ADM-19), newest first, filtered by type, status, the page they were sent from and
 * their sender. A sender named by nobody on record lists nothing.
 */
final readonly class ListFeedbackReports
{
    /**
     * Holds what the operation needs.
     */
    public function __construct(
        private FeedbackReportReader $reader,
        private FeedbackReportResources $resources,
    ) {}

    /**
     * One page of the reports.
     *
     * @param  ListFeedbackReportsRequest  $request  The filters and the page.
     * @return FeedbackReportList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListFeedbackReportsRequest $request): FeedbackReportList|Refusal
    {
        $page = $this->reader->page($request->type(), $request->status(), $request->pageText(), $request->senderId(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new FeedbackReportList($this->resources->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}

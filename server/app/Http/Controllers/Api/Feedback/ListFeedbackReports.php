<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Feedback;

use App\Http\Requests\Feedback\ListFeedbackReportsRequest;
use App\Http\Resources\Feedback\FeedbackReportList;
use App\Services\Feedback\FeedbackReportReader;
use App\Services\Feedback\FeedbackReportResources;
use App\Support\Refusal;

/**
 * List the feedback reports (docs/design.md ADM-19), newest first: the admin's page Feedback, which opens on
 * the new ones. A sender named by nobody on record lists nothing.
 */
final readonly class ListFeedbackReports
{
    /**
     * @param  FeedbackReportReader  $reader  The reports.
     * @param  FeedbackReportResources  $resources  The answer for each.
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

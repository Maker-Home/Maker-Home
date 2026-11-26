<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Feedback;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\Feedback\ListFeedbackReportsRequest;
use App\Http\Resources\Feedback\FeedbackReportList;
use App\Services\Feedback\FeedbackReportAnswers;
use App\Services\Feedback\FeedbackReportReader;
use App\Support\Refusal;

/**
 * List the feedback reports (docs/design.md ADM-19), newest first: the admin's page Feedback, which opens on
 * the new ones. A sender named by nobody on record lists nothing.
 */
final readonly class ListFeedbackReports
{
    /**
     * @param  FeedbackReportReader  $reader  The reports.
     * @param  FeedbackReportAnswers  $answers  The answer for each.
     * @param  PersonRecords  $people  The sender a filter names.
     */
    public function __construct(
        private FeedbackReportReader $reader,
        private FeedbackReportAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * One page of the reports.
     *
     * @param  ListFeedbackReportsRequest  $request  The filters and the page.
     * @return FeedbackReportList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListFeedbackReportsRequest $request): FeedbackReportList|Refusal
    {
        $senderId = $request->senderId();
        $senderKey = $senderId === null ? null : ($this->people->find($senderId)->id ?? 0);
        $page = $this->reader->page($request->type(), $request->status(), $request->pageText(), $senderKey, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new FeedbackReportList($this->answers->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}

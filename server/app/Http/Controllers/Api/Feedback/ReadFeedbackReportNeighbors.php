<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Feedback;

use App\Http\Requests\Feedback\ReadFeedbackReportNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Feedback\FeedbackReport;
use App\Services\Feedback\FeedbackReportReader;

/**
 * Read where a feedback report stands in the list of feedback reports (docs/design.md ADM-1, ADM-19): the
 * reports before and after it under the list's own filters and order, the newest first, its place and the
 * total, so that a report's page can step through the list it was opened from. The list shows every caller
 * who may read it every report, so the read asks the list's permission. A caller who may not see the report's
 * sender is refused, as reading the report refuses them. A report the filters no longer keep keeps its place by its own order; a sender's id that names
 * nobody lists nothing. Each neighbor is named by the start of its message, its first 120 characters with its
 * spaces and line breaks folded, as the list's row leads with it. The list is worked out afresh and nothing is
 * kept.
 */
final readonly class ReadFeedbackReportNeighbors
{
    /** The longest name a neighbor is given, in characters, its ellipsis included. */
    private const int NAME_MAX = 120;

    /**
     * @param  FeedbackReportReader  $reader  The list.
     */
    public function __construct(private FeedbackReportReader $reader) {}

    /**
     * The report's place.
     *
     * @param  ReadFeedbackReportNeighborsRequest  $request  The list's filters.
     * @param  FeedbackReport  $feedbackReportId  The report the path named.
     */
    public function __invoke(ReadFeedbackReportNeighborsRequest $request, FeedbackReport $feedbackReportId): ListNeighbors
    {
        $neighbors = $this->reader->neighbors($feedbackReportId, $request->type(), $request->status(), $request->pageText(), $request->senderId());

        return ListNeighbors::of($neighbors->map(static fn (FeedbackReport $report): ListNeighbor => new ListNeighbor($report->publicId(), self::nameOf($report->message))));
    }

    /**
     * The start of a message, as the report's neighbor is named: its spaces and line breaks folded to one
     * space, cut with an ellipsis where it is longer than a name is given.
     *
     * @param  string  $message  What the person typed.
     */
    private static function nameOf(string $message): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $message));

        return mb_strlen($line) > self::NAME_MAX ? mb_substr($line, 0, self::NAME_MAX - 1).'…' : $line;
    }
}

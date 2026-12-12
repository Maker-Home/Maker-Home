<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Feedback;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Router;

/**
 * `GET /admin/feedback/reports/{feedbackReportId}`: one feedback report (docs/design.md ADM-19, ADM-1,
 * `readFeedbackReport`), a record's page with no field of its own under the record head: what the person
 * typed, who sent it and when it arrived, the page it was sent from, a link only where that is a page of this
 * frontend's admin area or portal, the browser, the errors and the requests the page had, the pages a
 * recording went through, and the screenshot and the recording to look at and play, each read through this
 * frontend ({@see ShowFeedbackFile}). Every text is drawn as text. Where Save would stand, a new report offers
 * Declined and Done, a closed one Reopen, each acting at the first press, and More holds Delete, behind "are
 * you sure"; each is drawn disabled for a person who may not make its call. A press redraws the report's head
 * and summary in place ({@see self::PARTS}); Delete goes on to where the page was opened from. Opened from the
 * list of feedback reports, whose address its link carries ({@see FeedbackList}), it steps through the list
 * under the list's filters (readFeedbackReportNeighbors). Opened from another page of the admin screens, Back
 * alone leads there, its address kept ({@see OpenedFrom}); opened any other way, Back alone leads to Feedback.
 */
final readonly class ShowFeedbackReport
{
    /** The form of Done and Declined, as its refusal names it. */
    public const string CLOSE_FORM = 'closeReport';

    /** The form of Reopen. */
    public const string REOPEN_FORM = 'reopenReport';

    /** The form of Delete. */
    public const string DELETE_FORM = 'deleteReport';

    /** The parts a press redraws (public/assets/parts.js): the head, then the summary. */
    public const string PARTS = 'reportHead reportSummary';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  IdempotencyKeys  $keys  The keys the presses carry.
     * @param  Router  $router  Which addresses are pages of this frontend.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list's address, for Back alone.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private IdempotencyKeys $keys,
        private Router $router,
        private AdminResponses $pages,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the address it was opened from in `from`.
     * @param  string  $feedbackReportId  The report's id, from the path.
     */
    public function __invoke(Request $request, string $feedbackReportId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $report = $this->pool->readFeedbackReport($feedbackReportId)->answer();
        if ($report instanceof Refusal) {
            return $this->pages->refusedPage($report, 'readFeedbackReport', 'Feedback report');
        }

        return new Response($this->views->make('admin.feedback.show', [
            'report' => $report,
            'router' => $this->router,
            'closeKey' => $this->keys->forForm($request, self::CLOSE_FORM),
            'reopenKey' => $this->keys->forForm($request, self::REOPEN_FORM),
            // The neighbors are read once the report is given, and only where the list of feedback reports opened it.
            'steps' => $this->stepping->steps($request, FeedbackList::ROUTE, FeedbackList::OPERATION, $feedbackReportId, 'admin.feedback.show', 'feedbackReportId')
                ?? OpenedFrom::backAlone($request, $this->urls->route(FeedbackList::ROUTE), ListFeedback::TITLE),
            'kept' => OpenedFrom::kept($request),
        ])->render());
    }
}

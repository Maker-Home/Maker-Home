<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Feedback;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Router;

/**
 * `GET /admin/feedback/reports/{feedbackReportId}`: one feedback report (docs/design.md ADM-19,
 * `readFeedbackReport`): what the person typed, who sent it and when it arrived, the page it was sent from, a
 * link only where that is a page of this frontend's admin area or portal, the browser, the errors and the
 * requests the page had, the pages a recording went through, and the screenshot and the recording to look at
 * and play, each read through this frontend ({@see ShowFeedbackFile}). Every text is drawn as text. A new
 * report offers Done and Declined, a closed one Reopen, each acting at the first press, and every report
 * Delete, behind "are you sure"; each is drawn disabled for a person who may not make its call. A press
 * redraws the report's head and summary in place ({@see self::PARTS}); Delete goes back to the list.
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
     * @param  ApiClient  $api  The API.
     * @param  IdempotencyKeys  $keys  The keys the presses carry.
     * @param  Router  $router  Which addresses are pages of this frontend.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private IdempotencyKeys $keys,
        private Router $router,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $feedbackReportId  The report's id, from the path.
     */
    public function __invoke(Request $request, string $feedbackReportId): Response
    {
        $report = $this->api->readFeedbackReport($feedbackReportId);
        if ($report instanceof Refusal) {
            return $this->pages->refusedPage($report, 'readFeedbackReport', 'Feedback report');
        }

        return new Response($this->views->make('admin.feedback.show', [
            'report' => $report,
            'router' => $this->router,
            'closeKey' => $this->keys->forForm($request, self::CLOSE_FORM),
            'reopenKey' => $this->keys->forForm($request, self::REOPEN_FORM),
        ])->render());
    }
}

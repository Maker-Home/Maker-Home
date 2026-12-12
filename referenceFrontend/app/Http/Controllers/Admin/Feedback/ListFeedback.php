<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Feedback;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/feedback/reports`: the feedback reports (docs/design.md ADM-19, ADM-1, `listFeedbackReports`),
 * the newest first, a page of the API's list at a time: when each arrived, its type, its status, the start of
 * its message, leading to the report's page with the list's address so that page steps through the list, the
 * page it was sent from and who sent it. It is drawn from what the list declares ({@see FeedbackList}): its
 * address is read by the list's reader, and the API is asked with that. Over the list stands the list's bar ({@see ListBars}) with Type, Status, Page and Sender, sent by
 * its Apply, then Clear all, and the view New, which the menu opens. An address the reader had to mend is
 * answered with a redirect to the address as mended. A refusal of the list is the refused page.
 */
final readonly class ListFeedback
{
    /** The page's title. */
    public const string TITLE = 'Feedback';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  FeedbackList  $reports  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private FeedbackList $reports,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the page's cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(FeedbackList::ROUTE, FeedbackList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        // What the bar reads goes in the first round; the list itself once the address stands.
        $this->bars->ask($list, $query);
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $reports = $this->reports->page($query);
        if ($reports instanceof Refusal) {
            return $this->pages->refusedPage($reports, 'listFeedbackReports', self::TITLE);
        }
        $filters = $query->withoutPage();

        return new Response($this->views->make('admin.feedback.index', [
            'reports' => $reports,
            'bar' => $bar,
            'filtered' => $filters !== [],
            'kept' => $filters,
        ])->render());
    }
}

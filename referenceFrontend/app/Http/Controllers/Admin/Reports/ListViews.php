<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\SavedView;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Support\Api\ShownRefusal;
use App\Support\LocalPath;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Saved views and Export on an admin list whose report takes the list's filters (docs/design.md ADM-1,
 * REP-3): the list's own address, which the forms and pages of views and exports carry to come back to it
 * ({@see LIST}); and the view a list is opened with ({@see VIEW}), one of the caller's own views of the
 * list's report, read by `listSavedViews` with its key. The list turns the view's filters into its own.
 */
final readonly class ListViews
{
    /** The field that carries the address of the list a form or page came from. */
    public const string LIST = 'list';

    /** The query field that names the saved view a list is opened with. */
    public const string VIEW = 'savedViewId';

    /** The shape of a list's address: an admin page, its path alone. */
    private const string ADDRESS = '#^/admin(/[A-Za-z0-9]+)+$#';

    /** The shape of an id the API gives. */
    private const string ID = '/^[A-Za-z0-9]{22,64}$/';

    /** What a person reads where the view asked for is not one of theirs. */
    private const string NOT_FOUND = 'This saved view was not found. It may have been deleted.';

    /**
     * @param  ReportViews  $views  The caller's saved views.
     * @param  AdminAnswers  $answers  The refused page.
     * @param  AdminFeedback  $feedback  What the next page says.
     */
    public function __construct(
        private ReportViews $views,
        private AdminAnswers $answers,
        private AdminFeedback $feedback,
    ) {}

    /**
     * The address of the list a form or page came from, where the request carries one, in its query or
     * its form: an admin page's path alone, so it never leads off the frontend.
     *
     * @param  Request  $request  The request.
     * @return ?string Null where it carries none, or none of that shape.
     */
    public static function listOf(Request $request): ?string
    {
        $list = $request->input(self::LIST);

        return is_string($list) && LocalPath::is($list) && preg_match(self::ADDRESS, $list) === 1 ? $list : null;
    }

    /**
     * A list's address opened with one of its report's saved views.
     *
     * @param  string  $list  The list's address.
     * @param  string  $savedViewId  The view's id.
     */
    public static function opening(string $list, string $savedViewId): string
    {
        return $list.'?'.http_build_query([self::VIEW => $savedViewId]);
    }

    /**
     * The saved view a list is opened with, where its address names one. That the change before was
     * made, as that the view was saved, is said again on the list the browser goes on to.
     *
     * @param  Request  $request  The list's request.
     * @param  string  $reportKey  The list's report.
     * @param  string  $title  The list's title, for a refused page.
     * @return SavedView|Response|null The view; the refused page where it cannot be read or is not the
     *                                 caller's; null where the address names none.
     */
    public function opened(Request $request, string $reportKey, string $title): SavedView|Response|null
    {
        $savedViewId = $request->query(self::VIEW);
        if ($savedViewId === null) {
            return null;
        }
        if (! is_string($savedViewId) || preg_match(self::ID, $savedViewId) !== 1) {
            return $this->answers->shownRefusedPage(new ShownRefusal('notFound', self::NOT_FOUND), $title);
        }
        $views = $this->views->of($reportKey);
        if (! is_array($views)) {
            return $this->answers->refusedPage($views, 'listSavedViews', $title);
        }
        $view = ReportViews::find($views, $savedViewId);
        if ($view === null) {
            return $this->answers->shownRefusedPage(new ShownRefusal('notFound', self::NOT_FOUND), $title);
        }
        $done = $request->hasSession() ? $request->session()->get(AdminFeedback::DONE) : null;
        if (is_string($done)) {
            $this->feedback->done($done);
        }

        return $view;
    }
}

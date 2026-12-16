<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/reports/{reportKey}/saved-views/{savedViewId}`: deletes a saved view (docs/design.md
 * ADM-1), by `removeSavedView`, from behind the box that asks first. A schedule made from it goes on
 * sending what it copied. The browser goes to the report with no view.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class RemoveSavedView
{
    /** The form's name on the view's page. */
    public const string FORM = 'removeView';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form.
     * @param  string  $reportKey  The report's key, from the path.
     * @param  string  $savedViewId  The view's id, from the path.
     */
    public function __invoke(Request $request, string $reportKey, string $savedViewId): RedirectResponse
    {
        $page = $this->urls->route('admin.reports.view', ['reportKey' => $reportKey, 'savedViewId' => $savedViewId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'removeSavedView', self::FORM, $page);
        }
        $removed = $this->api->removeSavedView($savedViewId, $etag);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removeSavedView', self::FORM, $page);
        }

        return $this->outcome->to($this->urls->route('admin.reports.show', ['reportKey' => $reportKey]));
    }
}

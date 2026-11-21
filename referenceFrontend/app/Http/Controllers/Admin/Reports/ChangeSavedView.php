<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeSavedViewRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/reports/{reportKey}/savedViews/{savedViewId}`: updates a saved view (docs/design.md ADM-1,
 * REP-3), by `changeSavedView`: its name, its group, none where the form gives none, and its parameters,
 * sent whole. The browser goes to the report opened with the view.
 */
final readonly class ChangeSavedView
{
    /** The form's name on its page. */
    public const string FORM = 'changeView';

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
        $choices = ReportChoices::ofViewForm($request);
        $backTo = $this->urls->route('admin.reports.views.edit', ['reportKey' => $reportKey, 'savedViewId' => $savedViewId, ...$choices->query()]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeSavedView', self::FORM, $backTo);
        }
        $changed = $this->api->changeSavedView($savedViewId, new ChangeSavedViewRequest(
            name: FormInput::text($request, 'name'),
            groupBy: $choices->groupBy === '' ? null : $choices->groupBy,
            parameters: $choices->given(),
        ), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeSavedView', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.reports.view', ['reportKey' => $reportKey, 'savedViewId' => $savedViewId]), 'The view was updated.');
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Lists;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeSavedViewRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\RecordTags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `PATCH /admin/listViews/{savedViewId}/filters`: Save view, at the foot of the Views menu of a list's bar
 * while the open view is the person's own (docs/design.md ADM-1, REP-3), behind no confirm box. It puts
 * the filters and order of the list's address, which the form carries, in place of what the view held, by
 * `changeSavedView`: the parameters whole, and the order, none for the list's own. The browser goes back
 * to the list, which then has the view open; a refusal is shown on it.
 */
final readonly class UpdateListView
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  ListViewForms  $forms  The list the view is of.
     * @param  OrganizationTime  $time  The organization's time zone, which a day of the list's filters is in.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private ListViewForms $forms,
        private OrganizationTime $time,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form: the list's address.
     * @param  string  $savedViewId  The view's id, from the path.
     */
    public function __invoke(Request $request, string $savedViewId): RedirectResponse|Response
    {
        $list = $this->forms->listOf($request);
        if ($list === null) {
            return $this->forms->noList('Save view');
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeSavedView', ListViewForms::FORM, $this->forms->back($list));
        }
        $changed = $this->api->changeSavedView($savedViewId, new ChangeSavedViewRequest(
            sort: $list->query->get(ListDeclaration::SORT),
            parameters: $list->list->reportParameters($list->query, $this->time->zone()),
        ), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeSavedView', ListViewForms::FORM, $this->forms->back($list));
        }

        return $this->outcome->done($request, $this->forms->back($list), 'The view was saved.');
    }
}

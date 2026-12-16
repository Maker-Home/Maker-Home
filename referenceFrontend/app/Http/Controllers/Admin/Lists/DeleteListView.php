<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Lists;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\ListBar;
use App\Support\Admin\RecordTags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `DELETE /admin/list-views/{savedViewId}`: Delete, beside one of the person's own views in the Views menu
 * of a list's bar (docs/design.md ADM-1, REP-3), from behind the kit's confirm box, by `removeSavedView`.
 * A schedule made from it goes on sending what it copied. The browser goes back to the list at the
 * address the form carries, without the deleted view where that was the open one, so the list is drawn
 * at once with what was done; a refusal is shown on it.
 */
final readonly class DeleteListView
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  ListViewForms  $forms  The list the view is of.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private ListViewForms $forms,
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
            return $this->forms->noList('Delete view');
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'removeSavedView', ListViewForms::FORM, $this->forms->back($list));
        }
        $removed = $this->api->removeSavedView($savedViewId, $etag);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removeSavedView', ListViewForms::FORM, $this->forms->back($list));
        }

        $open = $this->forms->viewOf($list);

        return $this->outcome->shown($request, $this->forms->backWith($list, $open === $savedViewId ? null : $open), ListBar::PART);
    }
}

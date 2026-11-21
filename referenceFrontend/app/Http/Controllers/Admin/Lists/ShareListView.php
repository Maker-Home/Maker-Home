<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Lists;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeSavedViewRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `PATCH /admin/listViews/{savedViewId}/sharing`: Share or Unshare, one press on a row of the person's own
 * in the Views menu of a list's bar (docs/design.md ADM-1, REP-3), by `changeSavedView` with whether it is
 * shared and nothing else. The browser goes back to the list at the address the form carries; a refusal
 * is shown on it.
 */
final readonly class ShareListView
{
    /** The form's field of whether the view is to be shared: `1` to share, `0` to unshare. */
    public const string SHARED = 'shared';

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
     * @param  Request  $request  The form: whether to share, and the list's address.
     * @param  string  $savedViewId  The view's id, from the path.
     */
    public function __invoke(Request $request, string $savedViewId): RedirectResponse|Response
    {
        $list = $this->forms->listOf($request);
        if ($list === null) {
            return $this->forms->noList('Share view');
        }
        $shared = FormInput::ticked($request, self::SHARED);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeSavedView', ListViewForms::FORM, $this->forms->back($list));
        }
        $changed = $this->api->changeSavedView($savedViewId, new ChangeSavedViewRequest(shared: $shared), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeSavedView', ListViewForms::FORM, $this->forms->back($list));
        }

        return $this->outcome->done($request, $this->forms->back($list), $shared ? 'The view is shared.' : 'The view is no longer shared.');
    }
}

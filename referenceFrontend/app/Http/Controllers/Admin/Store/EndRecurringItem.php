<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/store/recurring/{recurringItemId}/ending`: end a recurring item (docs/design.md SVC-8,
 * endRecurringItem): it renews no more and runs to the end of what is paid, with nothing given back, and
 * its unit stays held until it is found empty; a donation stops at once. One asked to end already is answered as it is, so a
 * second press changes nothing. Back to the recurring item's page, keeping where it was opened from.
 */
final readonly class EndRecurringItem
{
    /** The form's name on the recurring item's page. */
    public const string FORM = 'endHolding';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The recurring item's page.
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
     * @param  Request  $request  The form, with the tag it was drawn with.
     * @param  string  $recurringItemId  The recurring item's id, from the path.
     */
    public function __invoke(Request $request, string $recurringItemId): RedirectResponse
    {
        $page = $this->urls->route('admin.store.recurring', ['recurringItemId' => $recurringItemId, ...OpenedFrom::kept($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'endRecurringItem', self::FORM, $page);
        }
        $ended = $this->api->endRecurringItem($recurringItemId, $etag);
        if ($ended instanceof Refusal) {
            return $this->outcome->refused($request, $ended, 'endRecurringItem', self::FORM, $page);
        }

        return $this->outcome->done($request, $page, $ended->item->donation
            ? $ended->item->name.' was stopped.'
            : ($ended->paidThrough === null
            ? $ended->item->name.' renews no more.'
            : $ended->item->name.' renews no more. It runs until '.MembershipWords::day($ended->paidThrough).'.'));
    }
}

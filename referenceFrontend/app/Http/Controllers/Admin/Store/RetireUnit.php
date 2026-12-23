<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\ListUrl;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/store/units/{itemUnitId}`: retire a unit, which is never free again and gives up its number
 * (SVC-1).
 *
 * A held unit is refused in the API's words, on the unit's page. Once the unit is gone the browser goes to
 * the item's page, with the way back the unit's page was opened with and never a way back to the unit
 * ({@see self::itemPage()}).
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class RetireUnit
{
    /** The form's name on the unit's page. */
    public const string FORM = 'retireUnit';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The unit's page and the units page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /** Send it. */
    public function __invoke(Request $request, string $itemUnitId): RedirectResponse
    {
        $page = $this->urls->route('admin.store.unit', ['itemUnitId' => $itemUnitId, ...OpenedFrom::kept($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'retireItemUnit', self::FORM, $page);
        }
        $retired = $this->api->retireItemUnit($itemUnitId, $etag);
        if ($retired instanceof Refusal) {
            return $this->outcome->refused($request, $retired, 'retireItemUnit', self::FORM, $page);
        }

        return $this->outcome->to($this->itemPage($request, $retired->unit->itemId));
    }

    /**
     * The item's page the browser goes to once the unit is gone, with the way back the unit's page was opened
     * with: that address itself where it is this item's page, which carries the item page's own way back; the
     * item's page with it as its way back where it is another page; the item's page stepping through the Store
     * where the unit's page was opened from nowhere, or from a place not believed
     * ({@see OpenedFrom::afterGone()}). The address always carries a way back, so the item's page never takes
     * the deleted unit's page, its Referer, for one.
     */
    private function itemPage(Request $request, string $itemId): string
    {
        $item = $this->urls->route('admin.store.show', ['itemId' => $itemId], false);
        $back = OpenedFrom::afterGone($request, $this->urls->route('admin.store.index', [], false));

        return parse_url($back, PHP_URL_PATH) === $item ? $this->urls->to($back) : $this->urls->to($item).'?'.http_build_query([ListUrl::FIELD => $back]);
    }
}

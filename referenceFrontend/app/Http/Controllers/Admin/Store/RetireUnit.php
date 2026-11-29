<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/store/units/{itemUnitId}`: retire a unit (docs/design.md SVC-1,
 * retireItemUnit), from the More of the unit's page: it is never free again and its number may be given to
 * another. A held unit is refused in the API's words, on the unit's page, keeping where it was opened from.
 * Then to the item's page, since the unit is gone ({@see self::itemPage()}): never with a way back to the unit.
 */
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

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with the tag it was drawn with.
     * @param  string  $itemUnitId  The unit's id, from the path.
     */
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

        return $this->outcome->done($request, $this->itemPage($request, $retired->unit->itemId), 'Unit '.$retired->unit->number.' was deleted. It is not given out again.');
    }

    /**
     * The item's page the browser goes to once the unit is gone, with the way back the unit's page was opened
     * with: that address itself where it is this item's page, which carries the item page's own way back (the
     * Store and its stepping); the item's page with it as its way back where it is another page; the item's
     * page stepping through the Store where the unit's page was opened from nowhere. The address always
     * carries a way back, so the item's page never takes the deleted unit's page, its Referer, for one.
     *
     * @param  Request  $request  The press, with where the unit's page was opened from.
     * @param  string  $itemId  The item the unit belonged to.
     */
    private function itemPage(Request $request, string $itemId): string
    {
        $item = $this->urls->route('admin.store.show', ['itemId' => $itemId], false);
        $from = OpenedFrom::kept($request)[ListAddress::FIELD] ?? null;
        $parts = ListAddress::parts($from);
        if ($from !== null && $parts !== null && ($parts['path'] ?? '') === $item) {
            return $this->urls->to($from);
        }

        return $this->urls->to($item).'?'.http_build_query([ListAddress::FIELD => $parts !== null ? $from : $this->urls->route('admin.store.index', [], false)]);
    }
}

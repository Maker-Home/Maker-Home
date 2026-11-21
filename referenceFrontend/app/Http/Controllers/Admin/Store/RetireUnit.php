<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/store/units/{itemUnitId}`: retire a unit (docs/design.md SVC-1,
 * retireItemUnit): it is never free again and its number may be given to another. A held unit is
 * refused in the API's words, on the unit's page. Back to the item's units.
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
        $page = $this->urls->route('admin.store.unit', ['itemUnitId' => $itemUnitId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'retireItemUnit', self::FORM, $page);
        }
        $retired = $this->api->retireItemUnit($itemUnitId, $etag);
        if ($retired instanceof Refusal) {
            return $this->outcome->refused($request, $retired, 'retireItemUnit', self::FORM, $page);
        }

        return $this->outcome->done($request, $this->urls->route('admin.store.show', ['itemId' => $retired->unit->itemId]), 'Unit '.$retired->unit->number.' was deleted. It is not given out again.');
    }
}

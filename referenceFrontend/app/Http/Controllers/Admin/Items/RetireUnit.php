<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Items;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/services/units/{itemUnitId}`: retire a unit (docs/design.md SVC-1,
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
     * @param  Request  $request  The form, which carries nothing but its token.
     * @param  string  $itemUnitId  The unit's id, from the path.
     */
    public function __invoke(Request $request, string $itemUnitId): RedirectResponse
    {
        $retired = $this->api->retireItemUnit($itemUnitId);
        if ($retired instanceof Refusal) {
            return $this->outcome->refused($request, $retired, 'retireItemUnit', self::FORM, $this->urls->route('admin.items.unit', ['itemUnitId' => $itemUnitId]));
        }

        return $this->outcome->done($request, $this->urls->route('admin.items.units', ['itemId' => $retired->itemId]), 'Unit '.$retired->number.' was deleted. It is not given out again.');
    }
}

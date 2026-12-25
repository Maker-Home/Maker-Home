<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\AddItemUnitRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\ChangeItemUnitRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RefererPage;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/store/{itemId}/units` and `PATCH /admin/store/units/{itemUnitId}`: add a unit to an item, free
 * from then on, or save a unit's page, which is its form (SVC-1).
 *
 * An add goes with the idempotency key its form carries, so a second press adds one unit (API-4).
 *
 * A change is sent only where the number or the location differs from what the page was drawn with, kept in
 * hidden fields, with the tag the page was drawn with. A refusal, such as a number another unit has, goes
 * back to the form in the API's words, with what was typed put back.
 */
final readonly class SaveUnit
{
    /** The form's name on its page. */
    public const string FORM = 'unit';

    /** The hidden field of the number the unit's page was drawn with. */
    public const string DRAWN_NUMBER = 'drawnNumber';

    /** The hidden field of the location the unit's page was drawn with. */
    public const string DRAWN_LOCATION = 'drawnLocation';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The units page, the form and the unit's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person may change units.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
    ) {}

    /**
     * Add the unit.
     *
     * @param  Request  $request  The form, with `number`, `location` and the idempotency key.
     */
    public function add(Request $request, string $itemId): RedirectResponse
    {
        $added = $this->api->addItemUnit($itemId, new AddItemUnitRequest(FormInput::text($request, 'number'), FormInput::text($request, 'location')), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($added instanceof Refusal) {
            return $this->outcome->refused($request, $added, 'addItemUnit', self::FORM, $this->urls->route('admin.store.units.new', ['itemId' => $itemId]));
        }

        $units = $this->urls->route('admin.store.show', ['itemId' => $itemId]);

        return $this->outcome->shown($request, RefererPage::at($request, $units) ?? $units, 'itemUnits');
    }

    /**
     * Change the unit: its page's Save.
     *
     * @param  Request  $request  The form, with `number`, `location`, what the page was drawn with and its tag.
     */
    public function change(Request $request, string $itemUnitId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.store.unit', ['itemUnitId' => $itemUnitId, ...OpenedFrom::kept($request)]);
        $number = FormInput::text($request, 'number');
        $location = FormInput::text($request, 'location');
        if (! $this->access->mayCall('changeItemUnit')
            || ($number === FormInput::text($request, self::DRAWN_NUMBER) && $location === FormInput::text($request, self::DRAWN_LOCATION))) {
            return $this->outcome->done($request, $backTo, 'Nothing changed');
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeItemUnit', self::FORM, $backTo);
        }
        $changed = $this->api->changeItemUnit($itemUnitId, new ChangeItemUnitRequest($number, $location), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeItemUnit', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $backTo, 'Unit saved');
    }
}

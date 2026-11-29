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
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RefererPage;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/store/{itemId}/units` and `PATCH /admin/store/units/{itemUnitId}`: add a unit to an item,
 * free from then on, from the form Add a unit opens on the item's Units card, and go back to the item's units,
 * at the page of them the person had ({@see RefererPage}); or the head's Save on a unit's page, which is its
 * form ({@see ShowUnit}), which sends its number and where it is (changeItemUnit) with the tag the page was
 * drawn with, only where either differs from what the page was drawn with ({@see DRAWN_NUMBER},
 * {@see DRAWN_LOCATION}), and goes back to the unit's page, keeping where it was opened from (docs/design.md
 * SVC-1, addItemUnit, changeItemUnit). A refusal, such as a number another unit has, goes back to the form in
 * the API's words, with what was typed put back.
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
     * @param  Request  $request  The form, with `number` and `location`.
     * @param  string  $itemId  The item's id, from the path.
     */
    public function add(Request $request, string $itemId): RedirectResponse
    {
        $added = $this->api->addItemUnit($itemId, new AddItemUnitRequest(FormInput::text($request, 'number'), FormInput::text($request, 'location')));
        if ($added instanceof Refusal) {
            return $this->outcome->refused($request, $added, 'addItemUnit', self::FORM, $this->urls->route('admin.store.units.new', ['itemId' => $itemId]));
        }

        $units = $this->urls->route('admin.store.show', ['itemId' => $itemId]);

        return $this->outcome->done($request, RefererPage::at($request, $units) ?? $units, 'Unit '.$added->number.' was added. It is free.');
    }

    /**
     * Change the unit: its page's Save.
     *
     * @param  Request  $request  The form, with `number`, `location`, what the page was drawn with and its tag.
     * @param  string  $itemUnitId  The unit's id, from the path.
     */
    public function change(Request $request, string $itemUnitId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.store.unit', ['itemUnitId' => $itemUnitId, ...OpenedFrom::kept($request)]);
        $number = FormInput::text($request, 'number');
        $location = FormInput::text($request, 'location');
        if (! $this->access->mayCall('changeItemUnit')
            || ($number === FormInput::text($request, self::DRAWN_NUMBER) && $location === FormInput::text($request, self::DRAWN_LOCATION))) {
            return $this->outcome->done($request, $backTo, 'Nothing was changed.');
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeItemUnit', self::FORM, $backTo);
        }
        $changed = $this->api->changeItemUnit($itemUnitId, new ChangeItemUnitRequest($number, $location), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeItemUnit', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $backTo, 'Unit '.$changed->unit->number.' was changed.');
    }
}

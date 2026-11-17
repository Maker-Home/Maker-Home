<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Items;

use App\ApiClient\AddItemUnitRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\ChangeItemUnitRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/services/{itemId}/units` and `PATCH /admin/services/units/{itemUnitId}`: add a unit
 * to an item, free from then on, or change a unit's number or where it is (docs/design.md SVC-1,
 * addItemUnit, changeItemUnit), and go back to the item's units. A refusal, such as a number
 * another unit has, goes back to the form in the API's words, with what was typed put back.
 */
final readonly class SaveUnit
{
    /** The form's name on its page. */
    public const string FORM = 'unit';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The units page and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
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
            return $this->outcome->refused($request, $added, 'addItemUnit', self::FORM, $this->urls->route('admin.items.units.new', ['itemId' => $itemId]));
        }

        return $this->outcome->done($request, $this->urls->route('admin.items.units', ['itemId' => $itemId]), 'Unit '.$added->number.' was added. It is free.');
    }

    /**
     * Change the unit.
     *
     * @param  Request  $request  The form, with `number` and `location`.
     * @param  string  $itemUnitId  The unit's id, from the path.
     */
    public function change(Request $request, string $itemUnitId): RedirectResponse
    {
        $changed = $this->api->changeItemUnit($itemUnitId, new ChangeItemUnitRequest(FormInput::text($request, 'number'), FormInput::text($request, 'location')));
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeItemUnit', self::FORM, $this->urls->route('admin.items.unit.edit', ['itemUnitId' => $itemUnitId]));
        }

        return $this->outcome->done($request, $this->urls->route('admin.items.units', ['itemId' => $changed->itemId]), 'Unit '.$changed->number.' was changed.');
    }
}

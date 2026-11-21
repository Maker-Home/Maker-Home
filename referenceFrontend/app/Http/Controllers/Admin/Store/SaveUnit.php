<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\AddItemUnitRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\ChangeItemUnitRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RefererPage;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/store/{itemId}/units` and `PATCH /admin/store/units/{itemUnitId}`: add a unit
 * to an item, free from then on, or change a unit's number or where it is (docs/design.md SVC-1,
 * addItemUnit, changeItemUnit), and go back to the item's units, at the page of them the person had; a unit
 * changed from its own page goes back to that page ({@see RefererPage}), which the modal then redraws in
 * place. A refusal, such as a number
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
            return $this->outcome->refused($request, $added, 'addItemUnit', self::FORM, $this->urls->route('admin.store.units.new', ['itemId' => $itemId]));
        }

        $units = $this->urls->route('admin.store.show', ['itemId' => $itemId]);

        return $this->outcome->done($request, RefererPage::at($request, $units) ?? $units, 'Unit '.$added->number.' was added. It is free.');
    }

    /**
     * Change the unit.
     *
     * @param  Request  $request  The form, with `number`, `location` and the tag it was drawn with.
     * @param  string  $itemUnitId  The unit's id, from the path.
     */
    public function change(Request $request, string $itemUnitId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.store.unit.edit', ['itemUnitId' => $itemUnitId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeItemUnit', self::FORM, $backTo);
        }
        $changed = $this->api->changeItemUnit($itemUnitId, new ChangeItemUnitRequest(FormInput::text($request, 'number'), FormInput::text($request, 'location')), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeItemUnit', self::FORM, $backTo);
        }

        $units = $this->urls->route('admin.store.show', ['itemId' => $changed->unit->itemId]);
        $page = RefererPage::at($request, $this->urls->route('admin.store.unit', ['itemUnitId' => $itemUnitId])) ?? RefererPage::at($request, $units);

        return $this->outcome->done($request, $page ?? $units, 'Unit '.$changed->unit->number.' was changed.');
    }
}

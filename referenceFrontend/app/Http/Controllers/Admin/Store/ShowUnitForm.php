<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/store/{itemId}/units/new` and `GET /admin/store/units/{itemUnitId}/edit`: the
 * form that adds a unit to an item or changes one (docs/design.md SVC-1, addItemUnit,
 * changeItemUnit): its number and where it is. A new one reads its item, for the title
 * (readItem); a change reads the unit (readItemUnit). One call each. The units page opens it in a
 * modal, and it is a page of its own with script off.
 */
final readonly class ShowUnitForm
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The form for a new unit.
     *
     * @param  string  $itemId  The item's id, from the path.
     */
    public function add(string $itemId): Response
    {
        $item = $this->api->readItem($itemId);
        if ($item instanceof Refusal) {
            return $this->pages->refusedPage($item, 'readItem', 'Add a unit');
        }

        return new Response($this->views->make('admin.store.unitForm', ['itemId' => $item->id, 'itemName' => $item->name, 'unit' => null, 'etag' => null])->render());
    }

    /**
     * The form that changes a unit.
     *
     * @param  string  $itemUnitId  The unit's id, from the path.
     */
    public function change(string $itemUnitId): Response
    {
        $read = $this->api->readItemUnit($itemUnitId);
        if ($read instanceof Refusal) {
            return $this->pages->refusedPage($read, 'readItemUnit', 'Edit the unit');
        }

        return new Response($this->views->make('admin.store.unitForm', ['itemId' => $read->unit->itemId, 'itemName' => null, 'unit' => $read->unit, 'etag' => $read->etag])->render());
    }
}

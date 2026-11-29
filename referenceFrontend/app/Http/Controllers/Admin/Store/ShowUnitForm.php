<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/store/{itemId}/units/new`: the form that adds a unit to an item (docs/design.md SVC-1,
 * addItemUnit): its number and where it is. It reads its item, for the title (readItem). One call. The
 * Units card of the item's page opens it in a modal, and it is a page of its own with script off. A unit is
 * changed on its own page ({@see ShowUnit}).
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

        return new Response($this->views->make('admin.store.unitForm', ['itemId' => $item->id, 'itemName' => $item->name])->render());
    }
}

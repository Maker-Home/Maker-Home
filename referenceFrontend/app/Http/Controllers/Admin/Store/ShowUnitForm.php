<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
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
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $access  Who is calling, read first.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $pages,
        private Factory $views,
        private CurrentPerson $access,
    ) {}

    /**
     * The form for a new unit.
     *
     * @param  string  $itemId  The item's id, from the path.
     */
    public function add(string $itemId): Response
    {
        $this->access->token();
        $item = $this->pool->readItem($itemId)->answer();
        if ($item instanceof Refusal) {
            return $this->pages->refusedPage($item, 'readItem', 'Add a unit');
        }

        return new Response($this->views->make('admin.store.unitForm', ['itemId' => $item->id, 'itemName' => $item->name])->render());
    }
}

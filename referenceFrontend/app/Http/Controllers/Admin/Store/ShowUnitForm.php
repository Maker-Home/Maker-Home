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
 * `GET /admin/store/{itemId}/units/new`: the form that adds a unit to an item, its number and where it is, in
 * a modal or as a page of its own with script off (SVC-1). It reads the item for its title.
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

    /** The form for a new unit. */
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

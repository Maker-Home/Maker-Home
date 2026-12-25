<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/store/{itemId}/units/new`: the form that adds a unit to an item, its number and where it is, in
 * a modal or as a page of its own with script off (SVC-1). It reads the item for its title. The form carries
 * an idempotency key, the one it last sent where that sending's outcome is not known, so a second press adds
 * one unit (API-4).
 */
final readonly class ShowUnitForm
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $pages,
        private Factory $views,
        private CurrentPerson $access,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The form for a new unit.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     */
    public function add(Request $request, string $itemId): Response
    {
        $this->access->token();
        $item = $this->pool->readItem($itemId)->answer();
        if ($item instanceof Refusal) {
            return $this->pages->refusedPage($item, 'readItem', 'Add a unit');
        }

        return new Response($this->views->make('admin.store.unitForm', ['itemId' => $item->id, 'itemName' => $item->name, 'idempotencyKey' => $this->keys->forForm($request, SaveUnit::FORM)])->render());
    }
}

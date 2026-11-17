<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Items;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/services/new` and `GET /admin/services/{itemId}/change`: the form that adds an item or
 * changes one (docs/design.md SVC-1, SVC-3): its name, a price by the month, by the year or both, who may
 * take it, its grace in days and whether it may be taken now; a new one also asks whether it hands out
 * numbered units, which never changes. A change starts from the item as readItem gives it, one
 * call; a new one calls nothing. The list opens it in a modal, and it is a page of its own with script off.
 */
final readonly class ShowItemForm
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
     * The page.
     *
     * @param  ?string  $itemId  The item changed, from the path; null for a new one.
     */
    public function __invoke(?string $itemId = null): Response
    {
        $item = null;
        if ($itemId !== null) {
            $item = $this->api->readItem($itemId);
            if ($item instanceof Refusal) {
                return $this->pages->refusedPage($item, 'readItem', 'Edit the service');
            }
        }

        return new Response($this->views->make('admin.items.form', ['item' => $item])->render());
    }
}

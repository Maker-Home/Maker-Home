<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/store`: the Store (docs/design.md SVC-1, SVC-3, SVC-7, POR-20, PAY-18): a page of the API's
 * list (listItems), which gives a person who may manage items every one, those not offered among them.
 * Each item shows its first picture small and its name, which opens its page, its type, its prices, how many of its units are free
 * and whether it is offered. New item and Edit are drawn disabled where the person may not manage items. One call.
 */
final readonly class ListItems
{
    /** The page's title. */
    public const string TITLE = 'Store';

    /** How many rows a screen shows before it is scrolled: the pictures of those after fetch lazily. */
    public const int FIRST_ROWS = 10;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $cursor = FormInput::query($request, 'cursor');
        $items = $this->api->listItems(cursor: $cursor);
        if ($items instanceof Refusal) {
            return $this->pages->refusedPage($items, 'listItems', self::TITLE);
        }

        return new Response($this->views->make('admin.store.index', [
            'items' => $items,
            'cursor' => $cursor,
            'mayManage' => $this->access->holds(PermissionKey::MoneyItemManage),
        ])->render());
    }
}

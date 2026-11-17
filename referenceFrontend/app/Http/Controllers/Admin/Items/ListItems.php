<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Items;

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
 * `GET /admin/services`: the Items page (docs/design.md SVC-1, SVC-3, SVC-7): a page of the API's list
 * (listItems), which gives a person who may manage items every one, those not offered among them.
 * Each item shows its prices, who may take it, its grace, whether it is offered, and for one with
 * numbered units how many are free. Add an item and Change are drawn where the person may manage
 * items, Units where they may see units, and Who holds what where they may list holdings. One call.
 */
final readonly class ListItems
{
    /** The page's title. */
    public const string TITLE = 'Store';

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

        return new Response($this->views->make('admin.items.index', [
            'items' => $items,
            'cursor' => $cursor,
            'mayManage' => $this->access->holds(PermissionKey::MoneyItemManage),
            'seesUnits' => $this->access->holds(PermissionKey::MembersItemUnitView),
            'listsHoldings' => $this->access->holds(PermissionKey::MembersRecurringItemList),
        ])->render());
    }
}

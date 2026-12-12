<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/store`: the Store (docs/design.md SVC-1, SVC-3, SVC-7, POR-20, PAY-18, ADM-1): a page of the
 * API's list (listItems), which gives a person who may manage items every one, those not offered among them,
 * read through the list's declaration ({@see StoreList}), whose address each row's link carries so the item's
 * page steps through the list. Each item shows its first picture small and its name, which opens its page,
 * its type, its prices, how many of its units are free and whether it is offered. New item leads to the new
 * item's page, drawn disabled where the person may not make an item. One call.
 */
final readonly class ListItems
{
    /** The page's title. */
    public const string TITLE = 'Store';

    /** How many rows a screen shows before it is scrolled: the pictures of those after fetch lazily. */
    public const int FIRST_ROWS = 10;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's address, which each row carries.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page's cursor.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(StoreList::ROUTE, StoreList::OPERATION);
        $query = ListReader::read($list, $request->query->all());
        $mended = $this->bars->mended($list, $request->query->all(), $query, null);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $cursor = $query->get(ListDeclaration::CURSOR);
        $items = $this->pool->listItems(cursor: $cursor, returnTotalSize: true)->answer();
        if ($items instanceof Refusal) {
            return $this->pages->refusedPage($items, 'listItems', self::TITLE);
        }

        return new Response($this->views->make('admin.store.index', [
            'items' => $items,
            'cursor' => $cursor,
            'from' => $this->bars->from($list, $query),
        ])->render());
    }
}

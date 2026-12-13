<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Picks;

use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Http\Controllers\Admin\Store\ListedItemsChoice;
use App\Support\Admin\RespondsWith;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET|POST /admin/picks/storeItems`: the Store's items whose name holds the words searched for, for the
 * line of pills that adds one (a course's or a general event's Store items, docs/design.md EVT-45, SVC-13):
 * every item, those the Store does not show among them, read as {@see ListedItemsChoice} reads them and
 * searched by name here, since the list takes no words ({@see PickSearch}). Only a person who manages items
 * reads every item, so the search asks that permission.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class SearchStoreItems
{
    /**
     * @param  ListedItemsChoice  $items  The Store's items.
     * @param  PickSearch  $search  The page.
     */
    public function __construct(
        private ListedItemsChoice $items,
        private PickSearch $search,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words in its query.
     */
    public function __invoke(Request $request): Response
    {
        return $this->search->page($request, 'Add a store item', ['listItems', 'changeItem'], function (string $words): array|Refusal {
            $known = $this->items->every();
            if ($known instanceof Refusal) {
                return $known;
            }

            return PickSearch::matching(array_map(static fn (array $item): array => ['id' => $item['id'], 'name' => ListedItemsChoice::nameOf($item), 'type' => null], array_values($known)), $words);
        }, 'listItems');
    }
}

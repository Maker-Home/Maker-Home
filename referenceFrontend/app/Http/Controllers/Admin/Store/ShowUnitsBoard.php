<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiPool;
use App\ApiClient\Item;
use App\ApiClient\ItemUnit;
use App\ApiClient\ItemUnitList;
use App\ApiClient\ItemUnitsByState;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\UnitState;
use App\Services\Admin\AdminResponses;
use App\Support\Admin\ItemWords;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/store/units`: the units board (docs/design.md SVC-14, ADM-1, listItems, listItemUnits): every
 * item with numbered units, each a card of its units as tiles, so where each unit stands is seen at a glance.
 * Under the page's head stands its bar ({@see UnitsBoardList}): Item, State and Location, Apply and Clear all,
 * the address holding the three. The page reads the items once ({@see ItemChoices}), keeps those with numbered
 * units, the one the Item pill names where it names one, then reads each item's units with the bar's state and
 * location, every item's first page together, and follows each item's pages to the end, up to
 * {@see self::MOST} units an item, past which its card says how many more there are and links to its page.
 * An item's head line is how many of its units stand in each state and how many people wait, as the item's row
 * gives them. A tile is a unit: where it is, its number in its state's tone, its holder's name where the API
 * gives it or else its state's words, faded where it is out of use, and a link to the unit's page that carries
 * the board's address as the way back. A person who may not list units gets the page that says so.
 */
final readonly class ShowUnitsBoard
{
    /** The page's title. */
    public const string TITLE = 'Units';

    /** The most units of one item the board draws. */
    public const int MOST = 1000;

    /** How many units are read a page: the largest the API gives. */
    private const int PAGE = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ItemChoices  $items  The items with numbered units, read once.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  ListRegistry  $lists  The registered lists, the board among them.
     * @param  ListBars  $bars  The board's bar.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private ItemChoices $items,
        private AdminResponses $pages,
        private ListRegistry $lists,
        private ListBars $bars,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the bar's filters in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $unopened = $this->pages->unlessRoleGrants('listItemUnits', self::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $list = $this->lists->named(UnitsBoardList::ROUTE, UnitsBoardList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $mended = $this->bars->mended($list, $request->query->all(), $query, null);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        // The items and what the bar reads go in the first round; every item's units in the next.
        $this->items->ask();
        $this->bars->ask($list, $query);
        $bar = $this->bars->bar($list, $query, null);
        $numbered = $this->items->numbered() ?? [];
        $chosen = $query->get(UnitsBoardList::ITEM);
        $items = array_values(array_filter($numbered, static fn (Item $item): bool => $chosen === null || $item->id === $chosen));
        $state = $query->get(UnitsBoardList::STATE);
        $location = $query->get(UnitsBoardList::LOCATION);
        $retired = $query->bool(ListFilter::RETIRED);
        /** @var array<string, PendingCall<ItemUnitList>> $first */
        $first = [];
        foreach ($items as $item) {
            $first[$item->id] = $this->pool->listItemUnits($item->id, $state, $location, $retired, limit: self::PAGE, returnTotalSize: true);
        }
        $cards = [];
        foreach ($items as $item) {
            $cards[] = $this->card($item, $first[$item->id]->answer(), $state, $location, $retired);
        }

        return new Response($this->views->make('admin.store.units', [
            'bar' => $bar,
            'cards' => $cards,
            'from' => $bar->from,
            'filtered' => $query->withoutPage() !== [],
            'kept' => $query->withoutPage(),
        ])->render());
    }

    /**
     * One item's card: the item, its units under the bar's filters up to {@see self::MOST}, how many more
     * there are, or the API's refusal.
     *
     * @param  Item  $item  The item.
     * @param  ItemUnitList|Refusal  $page  The first page of its units.
     * @param  ?string  $state  The state the bar keeps to.
     * @param  ?string  $location  The place the bar keeps to.
     * @param  ?bool  $retired  Whether the bar keeps to the retired units alone.
     * @return array{item: Item, units: list<ItemUnit>, more: int, refusal: ?Refusal}
     */
    private function card(Item $item, ItemUnitList|Refusal $page, ?string $state, ?string $location, ?bool $retired): array
    {
        if ($page instanceof Refusal) {
            return ['item' => $item, 'units' => [], 'more' => 0, 'refusal' => $page];
        }
        $total = $page->totalSize;
        $units = $page->items;
        while ($page instanceof ItemUnitList && $page->nextCursor !== null && count($units) < self::MOST) {
            $page = $this->pool->listItemUnits($item->id, $state, $location, $retired, $page->nextCursor, self::PAGE)->answer();
            if ($page instanceof ItemUnitList) {
                array_push($units, ...$page->items);
            }
        }
        $units = array_slice($units, 0, self::MOST);

        return ['item' => $item, 'units' => $units, 'more' => $total === null ? 0 : max(0, $total - count($units)), 'refusal' => null];
    }

    /**
     * The words a tile says under a unit's number: its holder's name where the API gives it, or else its state.
     *
     * @param  ItemUnit  $unit  The unit.
     */
    public static function note(ItemUnit $unit): string
    {
        return $unit->holder !== null ? $unit->holder->name : ItemWords::unitState($unit);
    }

    /**
     * Whether a unit is drawn faded: out of use.
     *
     * @param  ItemUnit  $unit  The unit.
     */
    public static function muted(ItemUnit $unit): bool
    {
        return $unit->state === UnitState::OutOfUse;
    }

    /**
     * How many of an item's units stand in one state, as the item gives the counts.
     *
     * @param  ItemUnitsByState  $counts  The item's counts.
     * @param  UnitState  $state  The state.
     */
    public static function count(ItemUnitsByState $counts, UnitState $state): int
    {
        return match ($state) {
            UnitState::Paid => $counts->paid,
            UnitState::Overdue => $counts->overdue,
            UnitState::ToClear => $counts->toClear,
            UnitState::Offered => $counts->offered,
            UnitState::Free => $counts->free,
            UnitState::OutOfUse => $counts->outOfUse,
        };
    }
}

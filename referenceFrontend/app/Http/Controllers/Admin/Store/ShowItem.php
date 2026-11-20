<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\ItemUnitList;
use App\ApiClient\ItemWaitlistEntry;
use App\ApiClient\ItemWaitlistEntryList;
use App\ApiClient\ItemWaitlistEntryState;
use App\ApiClient\PermissionKey;
use App\ApiClient\RecurringItem;
use App\ApiClient\RecurringItemList;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/store/{itemId}`: one item of the Store (docs/design.md SVC-1, SVC-4, SVC-6, SVC-12, POR-20)
 * with its cards. Pictures: its pictures in order, from the item's own answer, each small with Make first
 * and Remove, and the form that adds one; each picture is fetched by the
 * browser. Units, for an item with numbered units and a person who may see them: a page of its
 * units, retired ones among them (listItemUnits), by its own cursor ({@see UNITS_CURSOR}), each with its
 * number, where it is, whether it is free, held or retired, and who holds a held one, which is the
 * recurring item whose unit was not yet found empty, read for a person who may list recurring items
 * (listRecurringItems for the item, to the end of its pages, unfiltered). Recurring, for a person who may
 * list recurring items: the list of the item's recurring items ({@see ItemRecurringList}), a page of
 * listRecurringItems for the item at a time by the kit's cursor, each with its person, unit, amount, term,
 * status and paid-through day, under the list's bar (Views, Status, Included, Billed by, Apply) with Export
 * in the card's head; an address the list's reader had to mend is answered with a redirect to it before
 * anything is read. Waitlist, for an item with numbered units and the same person: the entries still waiting or
 * offered (listItemWaitlistEntries). Under the units, what plans include them, from the item's own answer,
 * which gives them only to a person who may manage items. Edit and the pictures' presses are drawn disabled where the person may
 * not manage items, and Add a unit and a unit's Edit where they may not manage units. One call for the item, and one or more for each card drawn:
 * the units, their holders where the units are drawn, the page of recurring items with the saved views of
 * their report and, for a person who may run reports, the catalogue of those they may run, and the waitlist.
 */
final readonly class ShowItem
{
    /** The parts Edit's save redraws: the header with the description, and the line of what includes its units. */
    public const string EDITED = 'itemHead itemIncluded';

    /** The query's name of the units' cursor, apart from the kit's cursor of the recurring items. */
    public const string UNITS_CURSOR = 'unitsCursor';

    /** How many records one call of a card reads: the largest page the API gives. */
    private const int READ = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  A card's refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key the form that adds a picture sends.
     * @param  Factory  $views  Blade.
     * @param  ItemRecurringList  $recurringList  The list of the item's recurring items.
     * @param  ListRegistry  $lists  The registered lists, that one among them.
     * @param  ListBars  $bars  The list's bar.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Factory $views,
        private ItemRecurringList $recurringList,
        private ListRegistry $lists,
        private ListBars $bars,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cursor of the page of units, and the recurring items' filters, open view and cursor.
     * @param  string  $itemId  The item's id, from the path.
     */
    public function __invoke(Request $request, string $itemId): Response|RedirectResponse
    {
        $lists = $this->access->holds(PermissionKey::MembersRecurringItemList);
        $list = $this->lists->named(ItemRecurringList::ROUTE);
        $query = null;
        $bar = null;
        if ($lists) {
            $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all(), [ItemRecurringList::PARAMETER => $itemId]));
            $asked = FormInput::query($request, ListDeclaration::VIEW);
            $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
            $mended = $this->bars->mended($list, array_diff_key($request->query->all(), [self::UNITS_CURSOR => true]), $query, $view);
            if ($mended !== null) {
                return new RedirectResponse($mended, 303);
            }
            $bar = $this->bars->bar($list, $query, $view);
            if ($bar->openView !== $view) {
                return new RedirectResponse($this->bars->address($list, $query, null), 303);
            }
        }
        $item = $this->api->readItem($itemId);
        if ($item instanceof Refusal) {
            return $this->pages->refusedPage($item, 'readItem', 'Item');
        }
        $cursor = FormInput::query($request, self::UNITS_CURSOR);
        $units = null;
        if ($item->numbered && $this->access->holds(PermissionKey::MembersItemUnitView)) {
            $read = $this->api->listItemUnits($itemId, $cursor);
            $units = $read instanceof ItemUnitList ? $read : $this->refusals->forPerson($read, 'listItemUnits');
        }
        $every = $lists && $units !== null ? $this->recurring($itemId) : null;
        $recurring = $query instanceof ListQuery ? $this->recurringPage($query) : null;
        $waitlist = $lists && $item->numbered ? $this->waitlist($itemId) : null;

        return new Response($this->views->make('admin.store.show', [
            'item' => $item,
            'units' => $units,
            'cursor' => $cursor,
            'recurring' => $recurring,
            'bar' => $bar,
            'recurringCursor' => $query?->get(ListDeclaration::CURSOR),
            'kept' => $query === null ? [] : [ItemRecurringList::PARAMETER => $itemId, ...$query->withoutPage()],
            'holders' => is_array($every) ? self::holders($every) : [],
            'waitlist' => $waitlist,
            'mayManage' => $this->access->holds(PermissionKey::MoneyItemManage),
            'mayManageUnits' => $this->access->holds(PermissionKey::MembersItemUnitManage),
            'pictureKey' => $this->keys->forForm($request, AddItemPicture::FORM),
        ])->render());
    }

    /**
     * A page of the list of the item's recurring items, under its filters.
     *
     * @param  ListQuery  $query  The list's query, the item and its page included.
     * @return RecurringItemList|ShownRefusal The page; its refusal, which the card shows above the rows.
     */
    private function recurringPage(ListQuery $query): RecurringItemList|ShownRefusal
    {
        $page = $this->recurringList->page($query);

        return $page instanceof RecurringItemList ? $page : $this->refusals->forPerson($page, 'listRecurringItems');
    }

    /**
     * The item's recurring items, every page of them, latest first as the API lists them, for the holders of its units.
     *
     * @param  string  $itemId  The item's id.
     * @return list<RecurringItem>|ShownRefusal The recurring items; the refusal of a page of them.
     */
    private function recurring(string $itemId): array|ShownRefusal
    {
        $all = [];
        $cursor = null;
        do {
            $page = $this->api->listRecurringItems($itemId, cursor: $cursor, limit: self::READ);
            if (! $page instanceof RecurringItemList) {
                return $this->refusals->forPerson($page, 'listRecurringItems');
            }
            array_push($all, ...$page->items);
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $all;
    }

    /**
     * The recurring item that holds each unit, by the unit's id: each whose unit was not yet found empty,
     * the last listed where two name one unit.
     *
     * @param  list<RecurringItem>  $recurring  The item's recurring items.
     * @return array<string, RecurringItem>
     */
    private static function holders(array $recurring): array
    {
        $held = [];
        foreach ($recurring as $one) {
            if ($one->unit !== null && $one->unitReleasedAt === null) {
                $held[$one->unit->id] = $one;
            }
        }

        return $held;
    }

    /**
     * The item's waitlist entries still waiting or offered, from the first page of its entries.
     *
     * @param  string  $itemId  The item's id.
     * @return list<ItemWaitlistEntry>|ShownRefusal The entries; the refusal of their list.
     */
    private function waitlist(string $itemId): array|ShownRefusal
    {
        $page = $this->api->listItemWaitlistEntries($itemId, null, null, self::READ);
        if (! $page instanceof ItemWaitlistEntryList) {
            return $this->refusals->forPerson($page, 'listItemWaitlistEntries');
        }

        return array_values(array_filter($page->items, static fn (ItemWaitlistEntry $entry): bool => in_array($entry->state, [ItemWaitlistEntryState::Waiting, ItemWaitlistEntryState::Offered], true)));
    }
}

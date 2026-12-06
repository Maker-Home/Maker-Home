<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiPool;
use App\ApiClient\Item;
use App\ApiClient\ItemInclude;
use App\ApiClient\ItemUnitList;
use App\ApiClient\ItemWaitlistEntry;
use App\ApiClient\ItemWaitlistEntryState;
use App\ApiClient\PendingCall;
use App\ApiClient\RecurringItem;
use App\ApiClient\RecurringItemList;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\IncludeStatus;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/store/{itemId}`: one item of the Store, a page that is its form (docs/design.md SVC-1, SVC-3,
 * SVC-4, SVC-6, SVC-11, SVC-12, SVC-13, POR-20, PAY-18, ADM-1, D317), under its head. Opened from the Store,
 * its head steps through that list ({@see Stepping}, with readItemNeighbors asked once the item is given) and
 * Back leads to the list; opened from another page of the admin screens, Back alone leads there
 * ({@see OpenedFrom}); opened any other way, Back alone leads to the Store. Every link and form of the page
 * that comes back to it carries where it was opened from, the bar and the pages of its recurring items and
 * the pages of its units among them, so a press keeps its stepping.
 *
 * Its first two sections are its form, which the head's Save sends ({@see ChangeItem}): Details (the name,
 * the description, who can buy it, the grace in days, whether it is offered and whether the Store shows it;
 * whether it is a donation and whether it has numbered units as text, since they are set when it is made) and
 * Prices (its prices, its tax class with who advised it, and for an item with numbered units what includes its
 * units, {@see ItemFormChoices}). Every field and Save are drawn disabled with the kit's sentence for a person
 * who may not call changeItem, the tax class also for one who may not set it. After them, the cards of other
 * records: Pictures, its pictures in order, from the item's own answer, each small with Make first and Remove,
 * and Add picture in the card's head, which opens the file chooser and sends the picture at once, with the key
 * it is drawn with, or with script off opens its form ({@see ShowAddItemPicture}); Units, for
 * an item with numbered units and a person who may see them: a page of its units, retired ones among them, the
 * first from the item's read, which names it as an include (`units`, API-25), and a later one from listItemUnits
 * by its own cursor ({@see UNITS_CURSOR}), each number leading to the unit's page, which steps
 * through them ({@see UnitList}), with where it is, whether it is free, held or retired, and who holds a held
 * one, which is the recurring item whose unit was not yet found empty, read for a person who may list
 * recurring items (listRecurringItems for the item, to the end of its pages, unfiltered), and Add a unit in the
 * card's head; Recurring, for a person who may list recurring items: the list of the item's recurring items
 * ({@see ItemRecurringList}), a page at a time by the kit's cursor, each person leading to the recurring item's
 * page, which steps through them, under the list's bar (Views, Status, Included, Billed by, Apply); an address
 * the list's reader had to mend is answered with a redirect to it before anything is read; Waitlist, for an
 * item with numbered units and the same person: the entries still waiting or offered, from the first page of
 * listItemWaitlistEntries, which the item's read gives as an include (`waitlistEntries`).
 * The page renews (<x-record-head renews>): the cards' presses redraw their own cards, and the open form takes
 * the item's new tag where what it holds is as drawn.
 *
 * `GET /admin/store/new` draws the new item's page ({@see create()}): Back alone to the Store, Create where
 * Save stands, Details and Prices alone, whether it is a donation and whether it has numbered units chosen
 * there, and the form's idempotency key.
 */
final readonly class ShowItem
{
    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'itemForm';

    /** The head of the page, a part of it. */
    public const string HEAD = 'itemHead';

    /**
     * The parts Save and Discard redraw (public/assets/parts.js): the head and everything under it, the form
     * among it, drawn again from the item as it stands with its new version tag.
     */
    public const string WHOLE = self::HEAD.' itemBody';

    /** The card of the item's pictures, which Add picture, Make first and Remove redraw. */
    public const string PICTURES = 'itemPictures';

    /** The query's name of the units' cursor, apart from the kit's cursor of the recurring items. */
    public const string UNITS_CURSOR = 'unitsCursor';

    /** What Back says where the page was not opened from the list. */
    public const string BACK_TO = 'Store';

    /** How many records one call of a card reads: the largest page the API gives. */
    private const int READ = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  AdminFeedback  $feedback  Whether a later call of the last save was refused after an earlier one saved.
     * @param  RefusalsForPeople  $refusals  A card's refusal as a person reads it.
     * @param  ItemFormChoices  $choices  What the fields choose from.
     * @param  IdempotencyKeys  $keys  A new item's idempotency key.
     * @param  Factory  $views  Blade.
     * @param  ItemRecurringList  $recurringList  The list of the item's recurring items.
     * @param  ListRegistry  $lists  The registered lists, that one among them.
     * @param  ListBars  $bars  The list's bar, and the addresses the rows of the units and the recurring items carry.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The Store, which Back leads to.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private ItemFormChoices $choices,
        private IdempotencyKeys $keys,
        private Factory $views,
        private ItemRecurringList $recurringList,
        private ListRegistry $lists,
        private ListBars $bars,
        private Stepping $stepping,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with where the page was opened from, the cursor of the page of units, and the recurring items' filters, open view and cursor.
     * @param  string  $itemId  The item's id, from the path.
     */
    public function __invoke(Request $request, string $itemId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $fromList = array_filter(array_intersect_key($request->query->all(), [ListAddress::FIELD => true, Stepping::AT => true]), 'is_string');
        $asked = array_diff_key($request->query->all(), [ListAddress::FIELD => true, Stepping::AT => true, self::UNITS_CURSOR => true]);
        $lists = $this->access->mayCall('listRecurringItems');
        $list = $this->lists->named(ItemRecurringList::ROUTE, ItemRecurringList::OPERATION);
        $query = null;
        $bar = null;
        // Who is calling, alone; then the item, and its recurring items with what their bar reads, together with the organization.
        $this->access->token();
        $askedItem = $this->pool->readItem($itemId, ItemInclude::Units->value.','.ItemInclude::WaitlistEntries->value);
        if ($lists) {
            $query = $this->bars->shownOnly($list, ListReader::read($list, $asked, [ItemRecurringList::PARAMETER => $itemId]));
            $view = FormInput::query($request, ListDeclaration::VIEW);
            $view = $view !== null && $this->bars->namesView($list, $view) ? $view : null;
            $mended = $this->bars->mended($list, $asked, $query, $view);
            if ($mended !== null) {
                return new RedirectResponse(self::withList($mended, $fromList), 303);
            }
            $this->bars->ask($list, $query);
            $bar = $this->bars->bar($list, $query, $view, $fromList);
            if ($bar->openView !== $view) {
                return new RedirectResponse(self::withList($this->bars->address($list, $query, null), $fromList), 303);
            }
        }
        $item = $askedItem->answer();
        if ($item instanceof Refusal) {
            return $this->pages->refusedPage($item, 'readItem', 'Item');
        }
        // The neighbors are read once the item is given, and only where the Store opened it.
        $steps = $this->stepping->steps($request, StoreList::ROUTE, StoreList::OPERATION, $itemId, 'admin.store.show', 'itemId')
            ?? OpenedFrom::backAlone($request, $this->urls->route(StoreList::ROUTE), self::BACK_TO);
        $fieldsOpen = $this->access->mayCall('changeItem');
        // Once the item is given, its units and what its form offers, together; then its holders.
        $cursor = FormInput::query($request, self::UNITS_CURSOR);
        $unitsDrawn = $item->numbered && $this->access->mayCall('listItemUnits');
        // The first page of the units is the item's include; a later one is asked of the list.
        $askedUnits = $unitsDrawn && $cursor !== null ? $this->pool->listItemUnits($itemId, $cursor, returnTotalSize: true) : null;
        // Where no holder is read for the units, the page of the holders goes in this round too.
        $askedRecurring = ! $unitsDrawn && $query instanceof ListQuery ? $this->recurringList->ask($query) : null;
        $choices = $this->choices->read($item, $fieldsOpen);
        $units = null;
        if ($askedUnits !== null) {
            $read = $askedUnits->answer();
            $units = $read instanceof ItemUnitList ? $read : $this->refusals->forPerson($read, 'listItemUnits');
        } elseif ($unitsDrawn) {
            $units = $item->included->units ?? self::notIncluded($item, ItemInclude::Units, 'this item\'s units');
        }
        $every = $lists && $units !== null ? $this->recurring($itemId) : null;
        $recurring = $query instanceof ListQuery ? $this->recurringPage($query, $askedRecurring) : null;
        $waitlist = $item->numbered && $this->access->mayCall('listItemWaitlistEntries') ? $this->waitlist($item) : null;
        $kept = RecordTags::keptFromSending($request, ChangeItem::FORM);
        $drawn = static fn (string $field, string $read): string => $kept && is_string($request->old($field)) ? $request->old($field) : $read;
        $unitList = $this->lists->named(UnitList::ROUTE, UnitList::OPERATION);

        return new Response($this->views->make('admin.store.show', [
            'item' => $item,
            'steps' => $steps,
            'fromList' => $fromList,
            'etag' => RecordTags::forForm($request, ChangeItem::FORM, $item->etag),
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            'fieldsOpen' => $fieldsOpen,
            'saveWhyOff' => $fieldsOpen ? null : NoPermission::WORDS,
            'drawnItem' => $drawn(ChangeItem::DRAWN_ITEM, ChangeItem::drawn($item)),
            'drawnTaxClass' => $drawn(ChangeItem::DRAWN_TAX_CLASS, $item->taxClassKey ?? ''),
            'idempotencyKey' => null,
            'pictureKey' => $this->keys->forForm($request, AddItemPicture::FORM),
            ...$choices,
            'units' => $units,
            'cursor' => $cursor,
            'unitsFrom' => self::fromWith($this->bars->from($unitList, ListReader::read($unitList, [], [UnitList::PARAMETER => $itemId])), $fromList),
            'recurring' => $recurring,
            'bar' => $bar,
            'recurringFrom' => $bar === null ? [] : self::fromWith($bar->from, $fromList),
            'recurringCursor' => $query?->get(ListDeclaration::CURSOR),
            'recurringKept' => $query === null ? [] : [ItemRecurringList::PARAMETER => $itemId, ...$query->withoutPage()],
            'holders' => is_array($every) ? self::holders($every) : [],
            'waitlist' => $waitlist,
        ])->render());
    }

    /**
     * `GET /admin/store/new`: the new item's page, with Back alone to the Store, Create, its Details and
     * Prices alone, and an idempotency key.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    public function create(Request $request): Response
    {
        $open = $this->access->mayCall('createItem');

        return new Response($this->views->make('admin.store.show', [
            'item' => null,
            'steps' => Steps::backAlone($this->urls->route(StoreList::ROUTE), self::BACK_TO),
            'fromList' => [],
            'etag' => null,
            'othersSaved' => null,
            'fieldsOpen' => $open,
            'saveWhyOff' => $open ? null : NoPermission::WORDS,
            'drawnItem' => null,
            'drawnTaxClass' => null,
            'idempotencyKey' => $this->keys->forForm($request, SaveItem::FORM),
            ...$this->choices->read(null, $open),
        ])->render());
    }

    /**
     * An address with the list the page was opened from kept in its query.
     *
     * @param  string  $address  The address.
     * @param  array<string, string>  $fromList  The list's address and place, as the page's query carried them.
     */
    private static function withList(string $address, array $fromList): string
    {
        return $fromList === [] ? $address : $address.(str_contains($address, '?') ? '&' : '?').http_build_query($fromList);
    }

    /**
     * What a row's link to a unit or a recurring item adds to its query: the address of its list on this page,
     * with where this page was opened from kept in it, so Back from the record leads to this page as it was
     * opened, its stepping included.
     *
     * @param  array<string, string>  $from  The list's address, as {@see ListBars::from()} gives it.
     * @param  array<string, string>  $fromList  Where this page was opened from.
     * @return array<string, string>
     */
    private static function fromWith(array $from, array $fromList): array
    {
        if (! isset($from[ListAddress::FIELD])) {
            return [];
        }
        $address = self::withList($from[ListAddress::FIELD], $fromList);

        return strlen($address) <= ListAddress::LENGTH ? [ListAddress::FIELD => $address] : $from;
    }

    /**
     * A page of the list of the item's recurring items, under its filters.
     *
     * @param  ListQuery  $query  The list's query, the item and its page included.
     * @param  ?PendingCall<RecurringItemList>  $asked  The page, asked with the same query; null to read it here.
     * @return RecurringItemList|ShownRefusal The page; its refusal, which the card shows above the rows.
     */
    private function recurringPage(ListQuery $query, ?PendingCall $asked): RecurringItemList|ShownRefusal
    {
        $page = $asked !== null ? $asked->answer() : $this->recurringList->page($query);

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
            $page = $this->pool->listRecurringItems(itemId: $itemId, cursor: $cursor, limit: self::READ)->answer();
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
     * The item's waitlist entries still waiting or offered, from the first page of its entries, which its read
     * gave.
     *
     * @param  Item  $item  The item, read with its entries included.
     * @return list<ItemWaitlistEntry>|ShownRefusal The entries; why they were not given.
     */
    private function waitlist(Item $item): array|ShownRefusal
    {
        $page = $item->included?->waitlistEntries;
        if ($page === null) {
            return self::notIncluded($item, ItemInclude::WaitlistEntries, 'this item\'s waitlist');
        }

        return array_values(array_filter($page->items, static fn (ItemWaitlistEntry $entry): bool => in_array($entry->state, [ItemWaitlistEntryState::Waiting, ItemWaitlistEntryState::Offered], true)));
    }

    /**
     * Why an include the item's read was asked for was not given, as a card draws a refusal in its place.
     *
     * @param  Item  $item  The item as read.
     * @param  ItemInclude  $include  The include.
     * @param  string  $what  What it holds, as the sentence names it.
     */
    private static function notIncluded(Item $item, ItemInclude $include, string $what): ShownRefusal
    {
        return IncludeStatus::shownOf($item->includable, $item->includeWaiting, $include, $what);
    }
}

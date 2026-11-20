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
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/store/{itemId}`: one item of the Store (docs/design.md SVC-1, SVC-4, SVC-6, SVC-12, POR-20)
 * with its cards. Pictures: its pictures in order, from the item's own answer, each small with Make first
 * and Remove, and the form that adds one; each picture is fetched by the
 * browser. Units, for an item with numbered units and a person who may see them: a page of its
 * units, retired ones among them (listItemUnits), each with its number, where it is, whether it is free,
 * held or retired, and who holds a held one. Recurring, for a person who may list recurring items: the
 * item's recurring items (listRecurringItems for the item, to the end of its pages), each with its person,
 * unit, amount, term, status and paid-through day; a recurring item whose unit was not yet found empty holds
 * that unit. Waitlist, for an item with numbered units and the same person: the entries still waiting or
 * offered (listItemWaitlistEntries). Under the units, what plans include them, from the item's own answer,
 * which gives them only to a person who may manage items. Edit and the pictures' presses are drawn disabled where the person may
 * not manage items, and Add a unit and a unit's Edit where they may not manage units. One call for the item, and one or more for each card drawn.
 */
final readonly class ShowItem
{
    /** The parts Edit's save redraws: the header with the description, and the line of what includes its units. */
    public const string EDITED = 'itemHead itemIncluded';

    /** How many records one call of a card reads: the largest page the API gives. */
    private const int READ = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  A card's refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key the form that adds a picture sends.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cursor of the page of units.
     * @param  string  $itemId  The item's id, from the path.
     */
    public function __invoke(Request $request, string $itemId): Response
    {
        $item = $this->api->readItem($itemId);
        if ($item instanceof Refusal) {
            return $this->pages->refusedPage($item, 'readItem', 'Item');
        }
        $cursor = FormInput::query($request, 'cursor');
        $units = null;
        if ($item->numbered && $this->access->holds(PermissionKey::MembersItemUnitView)) {
            $read = $this->api->listItemUnits($itemId, $cursor);
            $units = $read instanceof ItemUnitList ? $read : $this->refusals->forPerson($read, 'listItemUnits');
        }
        $lists = $this->access->holds(PermissionKey::MembersRecurringItemList);
        $recurring = $lists ? $this->recurring($itemId) : null;
        $waitlist = $lists && $item->numbered ? $this->waitlist($itemId) : null;

        return new Response($this->views->make('admin.store.show', [
            'item' => $item,
            'units' => $units,
            'cursor' => $cursor,
            'recurring' => $recurring,
            'holders' => is_array($recurring) ? self::holders($recurring) : [],
            'waitlist' => $waitlist,
            'mayManage' => $this->access->holds(PermissionKey::MoneyItemManage),
            'mayManageUnits' => $this->access->holds(PermissionKey::MembersItemUnitManage),
            'pictureKey' => $this->keys->forForm($request, AddItemPicture::FORM),
        ])->render());
    }

    /**
     * The item's recurring items, every page of them, latest first as the API lists them.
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

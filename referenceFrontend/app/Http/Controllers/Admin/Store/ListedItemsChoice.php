<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiPool;
use App\ApiClient\ItemList;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The Store items a course or a general event lists, as the group Store items of its Edit draws them
 * (docs/design.md EVT-45, SVC-13; changeCourse, changeEvent): a line of pills (<x-pills-field>), each item
 * the record lists a pill, in its order, named from the Store's items (listItems, whole to a person who
 * manages items, those the Store does not show among them, so marked), and the line adds one through a
 * search of them by name (App\Http\Controllers\Admin\Picks\SearchStoreItems). The pills go whole, in
 * their order, as one more field of the record's change, and only where they differ from what the group was
 * drawn with ({@see toSend()}). For a person who may not read every item the line is drawn as one they may
 * not see, with no item read, and nothing of it is sent.
 */
final readonly class ListedItemsChoice
{
    /** The field of the items listed, one value for each pill, as the operations name it. */
    public const string FIELD = 'itemIds';

    /** What an item the Store does not show is marked with, after its name. */
    public const string NOT_SHOWN = ' (not shown in the Store)';

    /** The hidden field that says the group was drawn, so that a form sent with no pill is told from one never sent. */
    public const string DRAWN = 'itemIdsDrawn';

    /** The hidden field that carries the items the group was drawn with, in their order, each id once, by a space. */
    public const string LISTED = 'itemIdsListed';

    /** The most items a course or a general event lists, which the form says. */
    public const int MOST = 20;

    /** The most items one call of the list asks for: the largest page the API gives. */
    private const int PAGE = 200;

    /** The most pages of the list the form reads. */
    private const int MOST_PAGES = 5;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  The list's refusal, as the form shows it.
     * @param  CurrentPerson  $person  Whether the person reads every item, as one who manages items does.
     */
    public function __construct(
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
        private CurrentPerson $person,
    ) {}

    /**
     * Whether the person reads every item, and so may choose among them: one who manages items.
     */
    public function mayChoose(): bool
    {
        return $this->person->mayCall('changeItem');
    }

    /**
     * Ask, in the request's pool, for the first page of the items, where the person may choose among them
     * ({@see rows()}). It sends nothing: each later page needs the cursor of the one before, and is read
     * alone as the rows are drawn.
     *
     * @param  ApiPool  $pool  The request's reads sent together.
     * @return ?PendingCall<ItemList> Null where the person may not choose, and nothing was asked.
     */
    public function askFirstPage(ApiPool $pool): ?PendingCall
    {
        return $this->mayChoose() ? $pool->listItems(limit: self::PAGE) : null;
    }

    /**
     * The line's pills: the items the record lists that are among the Store's items, in its order, each named
     * ({@see nameOf()}); or the list's refusal. None for a person who may not choose ({@see mayChoose()}).
     *
     * @param  list<string>  $listed  The ids of the items the record lists, in its order.
     * @param  ItemList|Refusal|null  $first  The first page as listItems answered it ({@see askFirstPage()}); null where it was not read, for a person who may not choose.
     * @return list<array{id: string, name: string, type: null}>|ShownRefusal
     */
    public function chosenAnswered(array $listed, ItemList|Refusal|null $first): array|ShownRefusal
    {
        if ($first === null || ! $this->mayChoose()) {
            return [];
        }
        $known = $this->every($first);
        if ($known instanceof Refusal) {
            return $this->refusals->forPerson($known, 'listItems');
        }
        $chosen = [];
        foreach (array_unique($listed) as $id) {
            if (isset($known[$id])) {
                $chosen[] = ['id' => $id, 'name' => self::nameOf($known[$id]), 'type' => null];
            }
        }

        return $chosen;
    }

    /**
     * Every item of the Store, by id, read a page at a time, at most {@see MOST_PAGES} pages; or the
     * list's refusal.
     *
     * @param  ItemList|Refusal|null  $first  The first page as listItems answered it; null to read it here.
     * @return array<string, array{id: string, name: string, shown: bool}>|Refusal
     */
    public function every(ItemList|Refusal|null $first = null): array|Refusal
    {
        $known = [];
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $read = $page === 0 && $first !== null ? $first : $this->pool->listItems(cursor: $cursor, limit: self::PAGE)->answer();
            if ($read instanceof Refusal) {
                return $read;
            }
            foreach ($read->items as $item) {
                $known[$item->id] = ['id' => $item->id, 'name' => $item->name, 'shown' => $item->shownInStore];
            }
            $cursor = $read->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return $known;
    }

    /**
     * The words an item is drawn with on its pill and in the search: its name, marked where the Store does
     * not show it.
     *
     * @param  array{id: string, name: string, shown: bool}  $item  The item, as {@see every()} reads it.
     */
    public static function nameOf(array $item): string
    {
        return $item['name'].($item['shown'] ? '' : self::NOT_SHOWN);
    }

    /**
     * The text the group carries of the items the record lists, in their order ({@see LISTED}).
     *
     * @param  ?list<string>  $listed  The ids of the items the record lists, in its order; null for none.
     */
    public static function listed(?array $listed): string
    {
        return implode(' ', $listed ?? []);
    }

    /**
     * The items to send with the record's change: the pills, in their order, each once, where the group was
     * drawn and they are other than it was drawn with; null where the group was not drawn, as for a person who
     * may not choose, or nothing of it changed.
     *
     * @param  Request  $request  The form.
     * @return ?list<string>
     */
    public static function toSend(Request $request): ?array
    {
        if (! $request->request->has(self::DRAWN)) {
            return null;
        }
        $sent = array_values(array_unique(FormInput::values($request, self::FIELD)));

        return implode(' ', $sent) === FormInput::text($request, self::LISTED) ? null : $sent;
    }
}

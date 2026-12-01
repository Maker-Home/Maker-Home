<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiPool;
use App\ApiClient\ItemList;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Documents\CarriedDocuments;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The Store items a course or a general event lists, as the group Store items of its Edit draws them
 * (docs/design.md EVT-45, SVC-13; changeCourse, changeEvent): the group ticks every item (listItems, whole
 * to a person who manages items, those the Store does not show among them), those the record lists first,
 * in its order, and the rest by name, each ticked one with its position (1, 2, …), and orders them as the
 * documents a course carries are ordered ({@see CarriedDocuments::ordered()}). The ticked ones go whole as
 * one more field of the record's change, and only where they differ from what the group was drawn with
 * ({@see toSend()}). After a refusal the ticks and positions sent are drawn back. For a person who may not
 * read every item the group is drawn disabled, with no item read, and nothing of it is sent.
 */
final readonly class ListedItemsChoice
{
    /** The field of the items ticked, as the operations name it. */
    public const string FIELD = 'itemIds';

    /** The group of fields of each item's position, by the item's id. */
    public const string POSITIONS = 'itemPositions';

    /** The hidden field that says the group was drawn, so that a form sent with nothing ticked is told from one never sent. */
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
     * The form's rows, each an item with whether the Store shows it, whether it is ticked and its position,
     * or the list's refusal; none for a person who may not choose ({@see mayChoose()}).
     *
     * @param  list<string>  $listed  The ids of the items the record lists, in its order.
     * @param  Request  $request  The request, with what the form's last sending left.
     * @return list<array{id: string, name: string, shown: bool, chosen: bool, position: string}>|ShownRefusal
     */
    public function rows(array $listed, Request $request): array|ShownRefusal
    {
        return $this->rowsAnswered($listed, $request, $this->mayChoose() ? $this->pool->listItems(limit: self::PAGE)->answer() : null);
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
     * The form's rows, from the first page of the items as it was answered and the later pages read in
     * turn ({@see rows()}).
     *
     * @param  list<string>  $listed  The ids of the items the record lists, in its order.
     * @param  Request  $request  The request, with what the form's last sending left.
     * @param  ItemList|Refusal|null  $first  The first page as listItems answered it; null where it was not read, for a person who may not choose.
     * @return list<array{id: string, name: string, shown: bool, chosen: bool, position: string}>|ShownRefusal
     */
    public function rowsAnswered(array $listed, Request $request, ItemList|Refusal|null $first): array|ShownRefusal
    {
        if ($first === null || ! $this->mayChoose()) {
            return [];
        }
        $known = [];
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $read = $page === 0 ? $first : $this->pool->listItems(cursor: $cursor, limit: self::PAGE)->answer();
            if ($read instanceof Refusal) {
                return $this->refusals->forPerson($read, 'listItems');
            }
            foreach ($read->items as $item) {
                $known[$item->id] = ['id' => $item->id, 'name' => $item->name, 'shown' => $item->shownInStore];
            }
            $cursor = $read->nextCursor;
            if ($cursor === null) {
                break;
            }
        }
        $positionsBefore = self::positionsBefore($request);
        $chosen = self::sentBefore($request, $positionsBefore) ?? $listed;
        $rows = [];
        foreach ($chosen as $id) {
            if (isset($known[$id])) {
                $rows[$id] = $known[$id] + ['chosen' => true, 'position' => $positionsBefore[$id] ?? (string) (count($rows) + 1)];
            }
        }
        $rest = array_diff_key($known, $rows);
        uasort($rest, static fn (array $one, array $other): int => strcasecmp($one['name'], $other['name']));
        foreach ($rest as $id => $item) {
            $rows[$id] = $item + ['chosen' => false, 'position' => $positionsBefore[$id] ?? ''];
        }

        return array_values($rows);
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
     * The items to send with the record's change: those ticked, in the order of their positions, where the
     * group was drawn and they are other than it was drawn with; null where the group was not drawn, as for
     * a person who may not choose, or nothing of it changed.
     *
     * @param  Request  $request  The form.
     * @return ?list<string>
     */
    public static function toSend(Request $request): ?array
    {
        if (! $request->request->has(self::DRAWN)) {
            return null;
        }
        $sent = CarriedDocuments::ordered(FormInput::values($request, self::FIELD), FormInput::named($request, self::POSITIONS));

        return implode(' ', $sent) === FormInput::text($request, self::LISTED) ? null : $sent;
    }

    /**
     * The items ticked when the form was last sent and refused, in the order they were sent; null where it
     * was not.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     * @param  array<string, string>  $positions  The positions sent then, by the item's id.
     * @return ?list<string>
     */
    private static function sentBefore(Request $request, array $positions): ?array
    {
        if (! $request->hasSession() || $request->old(self::DRAWN) === null) {
            return null;
        }
        $old = $request->old(self::FIELD);

        return CarriedDocuments::ordered(is_array($old) ? array_values(array_filter($old, is_string(...))) : [], $positions);
    }

    /**
     * The positions sent when the form was last sent and refused, by the item's id; empty where it was not.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     * @return array<string, string>
     */
    private static function positionsBefore(Request $request): array
    {
        if (! $request->hasSession() || $request->old(self::DRAWN) === null) {
            return [];
        }
        $old = $request->old(self::POSITIONS);
        $positions = [];
        foreach (is_array($old) ? $old : [] as $id => $position) {
            if (is_string($position)) {
                $positions[(string) $id] = $position;
            }
        }

        return $positions;
    }
}

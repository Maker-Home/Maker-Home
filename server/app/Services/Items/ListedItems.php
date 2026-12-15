<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Enums\Catalogue\RefusalCode;
use App\Models\Items\Item;
use App\Models\Items\ListedItem;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Support\Refusal;

/**
 * The Store items a program lists (docs/design.md EVT-45, SVC-13): the one place each list is written and
 * read. A list is in the order it is shown, at most {@see MOST}, each item once, sent whole and replacing
 * the program's own; a program starts with none. Any item can be listed, one the Store shows or one it does
 * not. A session lists none of its own: its list is its program's, read from there at each answer (P6).
 * Listing an item sells nothing and holds nothing. Each row goes through the audit path, as a change of the
 * program it belongs to.
 */
final readonly class ListedItems
{
    /** The most items a program lists. */
    public const int MOST = 20;

    /** The field of the input that sends a record's list. */
    public const string FIELD = 'itemIds';

    /**
     * The items a list sent names, in order, before anything is written.
     *
     * @param  list<string>  $ids  The public ids sent, in order, each once.
     * @return list<Item>|Refusal The items in the order sent; a refusal with code `unknownReference` naming
     *                            the place of an id that names no item.
     */
    public function checked(array $ids): array|Refusal
    {
        /** @var array<string, Item> $found */
        $found = $ids === [] ? [] : Item::query()->whereIn('public_id', $ids)->get()->keyBy('public_id')->all();
        $items = [];
        foreach ($ids as $index => $id) {
            $item = $found[$id] ?? null;
            if ($item === null) {
                return new Refusal(RefusalCode::UnknownReference, 'That names no item of the Store.', self::FIELD.' names an item that is not on record.', [self::FIELD.".{$index}" => 'No item has this id.']);
            }
            $items[] = $item;
        }

        return $items;
    }

    /**
     * Write a program's list whole, inside the caller's transaction.
     *
     * @param  Program  $program  The program, saved.
     * @param  list<Item>  $items  The list, as {@see checked()} answered it.
     */
    public function setOnProgram(Program $program, array $items): void
    {
        $this->set('program_id', $program->id, $items);
    }

    /**
     * Each program's items, in its order: one statement however many.
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @return array<int, list<Item>> By the program's row key; a program that lists none is left out.
     */
    public function ofPrograms(array $programKeys): array
    {
        return $this->of('program_id', $programKeys);
    }

    /**
     * The items each session lists, in order: its program's. One statement however many sessions, and none
     * where there are none.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, list<Item>> By the session's row key; a session that lists none has an empty list.
     */
    public function ofEach(array $sessions): array
    {
        $ofPrograms = $this->ofPrograms(array_values(array_unique(array_map(static fn (Session $session): int => $session->program_id, $sessions))));
        $lists = [];
        foreach ($sessions as $session) {
            $lists[$session->id] = $ofPrograms[$session->program_id] ?? [];
        }

        return $lists;
    }

    /**
     * The items the program an id names lists, in its order; none for an id that names no program.
     *
     * @param  string  $programId  The program's public id.
     * @return list<Item>
     */
    public function ofProgramId(string $programId): array
    {
        $key = Program::query()->where('public_id', $programId)->value('id');

        return is_int($key) ? ($this->ofPrograms([$key])[$key] ?? []) : [];
    }

    /**
     * The public ids of what {@see ofEach()} answers.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, list<string>> By the session's row key.
     */
    public function idsOfEach(array $sessions): array
    {
        return array_map(static fn (array $items): array => array_map(static fn (Item $item): string => $item->public_id, $items), $this->ofEach($sessions));
    }

    /**
     * Each record's items in its order: one statement.
     *
     * @param  string  $column  The column of the record a row belongs to.
     * @param  list<int>  $keys  The records' row keys.
     * @return array<int, list<Item>> By the record's row key.
     */
    private function of(string $column, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $rows = Item::query()->join('listed_items', 'listed_items.item_id', '=', 'items.id')
            ->whereIn("listed_items.{$column}", array_values(array_unique($keys)))
            ->orderBy("listed_items.{$column}")->orderBy('listed_items.position')
            ->get(['items.*', "listed_items.{$column} as listed_by"])->all();
        $lists = [];
        foreach ($rows as $item) {
            $key = (int) $item->getAttribute('listed_by');
            $item->offsetUnset('listed_by');
            $item->syncOriginal();
            $lists[$key][] = $item;
        }

        return $lists;
    }

    /**
     * Write a record's list whole: each row kept at its new place, each one not sent removed, and each new
     * one added, every row through the audit path. A row that does not change is not written; a place is
     * checked when the change commits, so rows trade places one by one.
     *
     * @param  string  $column  The column of the record a row belongs to.
     * @param  int  $key  The record's row key.
     * @param  list<Item>  $items  The list.
     */
    private function set(string $column, int $key, array $items): void
    {
        $wanted = [];
        foreach ($items as $index => $item) {
            $wanted[$item->id] = $index + 1;
        }
        foreach (ListedItem::query()->where($column, $key)->orderBy('id')->lockForUpdate()->get()->all() as $row) {
            if (! isset($wanted[$row->item_id])) {
                $row->delete();

                continue;
            }
            $row->position = $wanted[$row->item_id];
            if ($row->isDirty()) {
                $row->save();
            }
            unset($wanted[$row->item_id]);
        }
        foreach ($wanted as $itemKey => $position) {
            (new ListedItem([$column => $key, 'item_id' => $itemKey, 'position' => $position]))->save();
        }
    }
}

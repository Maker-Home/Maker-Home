<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Enums\Catalogue\RefusalCode;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Items\Item;
use App\Models\Items\ListedItem;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;

/**
 * The Store items a course and a general event list (docs/design.md EVT-45, SVC-13): the one place each
 * list is written and read. A list is in the order it is shown, at most {@see MOST}, each item once,
 * sent whole and replacing the record's own; a record starts with none. Any item can be listed, one the
 * Store shows or one it does not. A class lists none of its own: its list is its course's, read from there
 * at each answer (P6). Listing an item sells nothing and holds nothing. Each row goes through the audit
 * path, as a change of the record it belongs to.
 */
final readonly class ListedItems
{
    /** The most items a course or a general event lists. */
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
     * Write a course's list whole, inside the caller's transaction.
     *
     * @param  Course  $course  The course, saved.
     * @param  list<Item>  $items  The list, as {@see checked()} answered it.
     */
    public function setOnCourse(Course $course, array $items): void
    {
        $this->set('course_id', $course->id, $items);
    }

    /**
     * Write a general event's list whole, inside the caller's transaction.
     *
     * @param  Event  $event  The general event, saved.
     * @param  list<Item>  $items  The list, as {@see checked()} answered it.
     */
    public function setOnEvent(Event $event, array $items): void
    {
        $this->set('event_id', $event->id, $items);
    }

    /**
     * Take an event's own list off it, as it becomes a class, whose list is its course's.
     *
     * @param  Event  $event  The event, saved.
     */
    public function dropOf(Event $event): void
    {
        $this->set('event_id', $event->id, []);
    }

    /**
     * Give each event made from another, a repeat or one started from it, a copy of the list of the event it
     * was made from, where both are general events: a class's list is its course's.
     *
     * @param  Event  $source  The event copied.
     * @param  list<Event>  $made  The events made from it, saved.
     */
    public function copyTo(Event $source, array $made): void
    {
        if ($source->course_id !== null) {
            return;
        }
        $items = $this->ofEvents([$source->id])[$source->id] ?? [];
        if ($items === []) {
            return;
        }
        foreach ($made as $event) {
            if ($event->course_id === null) {
                $this->set('event_id', $event->id, $items);
            }
        }
    }

    /**
     * Each course's items, in its order: one statement however many.
     *
     * @param  list<int>  $courseKeys  The courses' row keys.
     * @return array<int, list<Item>> By the course's row key; a course that lists none is left out.
     */
    public function ofCourses(array $courseKeys): array
    {
        return $this->of('course_id', $courseKeys);
    }

    /**
     * Each general event's own items, in its order: one statement however many.
     *
     * @param  list<int>  $eventKeys  The events' row keys.
     * @return array<int, list<Item>> By the event's row key; an event that lists none is left out.
     */
    public function ofEvents(array $eventKeys): array
    {
        return $this->of('event_id', $eventKeys);
    }

    /**
     * The items each event lists, in order: a class's its course's, a general event's its own. One
     * statement however many events, and none where there are none.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, list<Item>> By the event's row key; an event that lists none has an empty list.
     */
    public function ofEach(array $events): array
    {
        $courseKeys = [];
        $eventKeys = [];
        foreach ($events as $event) {
            if ($event->course_id !== null) {
                $courseKeys[$event->course_id] = $event->course_id;
            } else {
                $eventKeys[$event->id] = $event->id;
            }
        }
        $ofCourses = [];
        $ofEvents = [];
        if ($courseKeys !== [] || $eventKeys !== []) {
            $rows = Item::query()->join('listed_items', 'listed_items.item_id', '=', 'items.id')
                ->where(static function (Builder $either) use ($courseKeys, $eventKeys): void {
                    $either->whereIn('listed_items.course_id', array_values($courseKeys))->orWhereIn('listed_items.event_id', array_values($eventKeys));
                })
                ->orderBy('listed_items.position')->orderBy('listed_items.id')
                ->get(['items.*', 'listed_items.course_id as listed_course', 'listed_items.event_id as listed_event'])->all();
            foreach ($rows as $item) {
                $course = $item->getAttribute('listed_course');
                $event = $item->getAttribute('listed_event');
                $item->offsetUnset('listed_course');
                $item->offsetUnset('listed_event');
                $item->syncOriginal();
                if ($course !== null) {
                    $ofCourses[(int) $course][] = $item;
                } else {
                    $ofEvents[(int) $event][] = $item;
                }
            }
        }
        $lists = [];
        foreach ($events as $event) {
            $lists[$event->id] = $event->course_id !== null ? ($ofCourses[$event->course_id] ?? []) : ($ofEvents[$event->id] ?? []);
        }

        return $lists;
    }

    /**
     * The items the course an id names lists, in its order; none for an id that names no course.
     *
     * @param  string  $courseId  The course's public id.
     * @return list<Item>
     */
    public function ofCourseId(string $courseId): array
    {
        $key = Course::query()->where('public_id', $courseId)->value('id');

        return is_int($key) ? ($this->ofCourses([$key])[$key] ?? []) : [];
    }

    /**
     * The items the event an id names lists, in its order, a class's its course's; none for an id that
     * names no event.
     *
     * @param  string  $eventId  The event's public id.
     * @return list<Item>
     */
    public function ofEventId(string $eventId): array
    {
        $event = Event::query()->where('public_id', $eventId)->first();

        return $event === null ? [] : $this->ofEach([$event])[$event->id];
    }

    /**
     * The public ids of what {@see ofEach()} answers.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, list<string>> By the event's row key.
     */
    public function idsOfEach(array $events): array
    {
        return array_map(static fn (array $items): array => array_map(static fn (Item $item): string => $item->public_id, $items), $this->ofEach($events));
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

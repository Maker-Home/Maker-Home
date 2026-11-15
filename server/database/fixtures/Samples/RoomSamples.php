<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Models\Rooms\Room;
use App\Services\EventCategories\EventCategories;
use App\Services\Rooms\Rooms;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * The second chapter of the sample set: the rooms and the categories of event. Each is found by its name
 * among those in use, and made where it is not there. The retired room is made and retired once, with
 * the rooms, when none of them was there yet.
 */
final readonly class RoomSamples implements SampleChapter
{
    /**
     * @param  Rooms  $rooms  The rooms.
     * @param  EventCategories  $categories  The categories.
     */
    public function __construct(
        private Rooms $rooms,
        private EventCategories $categories,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'rooms';
    }

    /**
     * What the chapter holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'rooms and categories';
    }

    /**
     * Find or make every room and category.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        $made = 0;
        $inUse = [];
        foreach (self::every(fn (PageRequest $page): Page|Refusal => $this->rooms->inUse($page)) as $room) {
            $inUse[$room->name] = $room;
        }
        $none = array_intersect_key($inUse, array_flip(SampleSetWords::ROOMS)) === [];
        foreach (SampleSetWords::ROOMS as $key => $name) {
            $room = $inUse[$name] ?? null;
            if ($room === null) {
                $room = $this->rooms->create($name);
                $made++;
            }
            $context->rooms[$key] = Rooms::facts($room);
        }
        if ($none) {
            $this->rooms->retire($this->rooms->create(SampleSetWords::RETIRED_ROOM));
            $made++;
        }
        $categories = [];
        foreach (self::every(fn (PageRequest $page): Page|Refusal => $this->categories->inUse($page)) as $category) {
            $categories[$category->name] = $category;
        }
        foreach (SampleSetWords::CATEGORIES as $key => $name) {
            $category = $categories[$name] ?? null;
            if ($category === null) {
                $category = $this->categories->create($name);
                $made++;
            }
            $context->categories[$key] = EventCategories::facts($category);
        }

        return $made;
    }

    /**
     * The chapter does nothing through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * The chapter adds nothing later.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Every item of a paged list.
     *
     * @template TItem
     *
     * @param  \Closure(PageRequest): (Page<TItem>|Refusal)  $page  Reads one page.
     * @return list<TItem>
     *
     * @throws \LogicException When the list refuses its own cursor.
     */
    public static function every(\Closure $page): array
    {
        $items = [];
        $cursor = null;
        do {
            $read = $page(new PageRequest($cursor, PageRequest::MAXIMUM_LIMIT));
            if ($read instanceof Refusal) {
                throw new \LogicException('A list refused its own cursor.');
            }
            array_push($items, ...$read->items);
            $cursor = $read->nextCursor;
        } while ($cursor !== null);

        return $items;
    }
}

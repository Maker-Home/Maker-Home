<?php

declare(strict_types=1);

namespace App\Services\EventCategories;

use App\Contracts\Events\EventCategoryRepository;
use App\Models\EventCategories\EventCategory;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Events\EventCategoryDetails;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The categories of event (docs/design.md EVT-29, OPS-9): the one place a category is made, renamed,
 * retired, found and listed, and the parts of events' book of categories ({@see EventCategoryRepository}). Who
 * may do so is the permission function's; each change is audited.
 *
 * A category is a name the organization enters: no name is held here. It knows nothing of the events
 * that name it. A category is retired and never deleted, at any time, and retiring asks nothing of the
 * events: a retired category is listed nowhere and offered to no new event, and is still found by its id
 * and by its row, with its name, so those events go on showing it. A retired category may still be
 * renamed, for the same reason. A change takes the category's row for update, so two changes of one
 * category take turns.
 */
final readonly class EventCategories implements EventCategoryRepository
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the list.
     * @param  ClockInterface  $clock  The moment a category is retired.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private ClockInterface $clock,
    ) {}

    /**
     * Make a category.
     *
     * @param  string  $name  Its name, as an admin typed it.
     */
    public function create(string $name): EventCategory
    {
        return $this->connections->connection()->transaction(static function () use ($name): EventCategory {
            $category = new EventCategory(['name' => $name, 'retired_at' => null]);
            $category->save();

            return $category;
        });
    }

    /**
     * Rename a category, retired or not. A name that is the one it has writes nothing.
     *
     * @param  EventCategory  $category  The category; it is given the stored values after the change.
     * @param  string  $name  Its new name.
     */
    public function rename(EventCategory $category, string $name): EventCategory
    {
        return $this->connections->connection()->transaction(static function () use ($category, $name): EventCategory {
            $stored = EventCategory::query()->whereKey($category->id)->lockForUpdate()->firstOrFail();
            $stored->name = $name;
            if ($stored->isDirty()) {
                $stored->save();
            }
            $category->setRawAttributes($stored->getAttributes(), true);

            return $category;
        });
    }

    /**
     * Retire a category now. A category retired already is left as it is, with the moment it was retired.
     *
     * @param  EventCategory  $category  The category; it is given the stored values after the change.
     */
    public function retire(EventCategory $category): EventCategory
    {
        return $this->connections->connection()->transaction(function () use ($category): EventCategory {
            $stored = EventCategory::query()->whereKey($category->id)->lockForUpdate()->firstOrFail();
            if ($stored->retired_at === null) {
                $stored->retired_at = CarbonImmutable::instance($this->clock->now());
                $stored->save();
            }
            $category->setRawAttributes($stored->getAttributes(), true);

            return $category;
        });
    }

    /**
     * A category's record by its public id, retired or not.
     *
     * @param  string  $publicId  The public id as it arrived.
     * @return ?EventCategory Null for an id that names no category.
     */
    public function record(string $publicId): ?EventCategory
    {
        return EventCategory::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of the categories not retired, by name.
     *
     * @param  PageRequest  $page  The page asked for.
     * @return Page<EventCategory>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function inUse(PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = EventCategory::query()->whereNull('retired_at')->orderBy('name')->orderBy('id');

        /** @var Page<EventCategory>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * A category by its public id, retired or not, as the parts of events read it.
     *
     * @param  string  $eventCategoryId  The public id as it arrived.
     * @return ?EventCategoryDetails Null only for an id that names no category.
     */
    #[\Override]
    public function find(string $eventCategoryId): ?EventCategoryDetails
    {
        $category = $this->record($eventCategoryId);

        return $category === null ? null : self::getDetails($category);
    }

    /**
     * The categories of some row keys, retired ones included, as the parts of events read them.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, EventCategoryDetails> By row key; a key that names no category is left out.
     */
    #[\Override]
    public function getByKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $found = [];
        foreach (EventCategory::query()->whereIn('id', array_values(array_unique($keys)))->get() as $category) {
            $found[$category->id] = self::getDetails($category);
        }

        return $found;
    }

    /**
     * A category's facts, as the parts of events read them.
     *
     * @param  EventCategory  $category  The category, saved.
     */
    public static function getDetails(EventCategory $category): EventCategoryDetails
    {
        return new EventCategoryDetails($category->id, $category->public_id, $category->name, $category->retired_at !== null);
    }
}

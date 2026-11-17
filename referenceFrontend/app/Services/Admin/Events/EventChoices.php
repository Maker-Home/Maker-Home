<?php

declare(strict_types=1);

namespace App\Services\Admin\Events;

use App\ApiClient\AccessArea;
use App\ApiClient\ApiClient;
use App\ApiClient\Course;
use App\ApiClient\EventCategoryHeading;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * What the event forms offer to choose from, as the API answers it now (docs/design.md EVT-1, EVT-25,
 * EVT-29, D305): the areas, the categories and the courses in use, each the first page of its list, the
 * largest the API gives. Nothing is kept: a form asks again each time it is drawn, so an area retired a
 * minute ago is no longer offered. A list the API refuses is offered empty, beside the refusal.
 */
final readonly class EventChoices
{
    /** The most of each offered: the largest page the API gives. */
    public const int MOST = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The areas that are not retired, by name, which an event may be held in.
     *
     * @return list<AccessArea>|ShownRefusal
     */
    public function areas(): array|ShownRefusal
    {
        $areas = $this->api->listAreas(limit: self::MOST);

        return $areas instanceof Refusal ? $this->refusals->forPerson($areas, 'listAreas') : array_values(array_filter($areas->items, static fn (AccessArea $area): bool => $area->retiredAt === null));
    }

    /**
     * The categories in use, by name.
     *
     * @return list<EventCategoryHeading>|ShownRefusal
     */
    public function categories(): array|ShownRefusal
    {
        $categories = $this->api->listEventCategories(limit: self::MOST);

        return $categories instanceof Refusal ? $this->refusals->forPerson($categories, 'listEventCategories') : $categories->items;
    }

    /**
     * The courses in use, by name.
     *
     * @return list<Course>|ShownRefusal
     */
    public function courses(): array|ShownRefusal
    {
        $courses = $this->api->listCourses(limit: self::MOST);

        return $courses instanceof Refusal ? $this->refusals->forPerson($courses, 'listCourses') : $courses->items;
    }
}

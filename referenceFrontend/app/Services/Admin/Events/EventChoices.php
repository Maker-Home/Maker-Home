<?php

declare(strict_types=1);

namespace App\Services\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\AreaSummary;
use App\ApiClient\Certification;
use App\ApiClient\Course;
use App\ApiClient\EventCategoryHeading;
use App\ApiClient\Refusal;
use App\ApiClient\RosterType;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * What the event forms offer to choose from, as the API answers it now (docs/design.md EVT-1, EVT-25,
 * EVT-29, D305, CERT-5): the areas an event can be held in, the categories, the courses in use, the
 * certifications a course can grant or require and the roster types a course can choose, each the
 * first page of its list, the largest the API gives. The areas come from the events part's own list, so
 * that whoever manages events chooses one without being able to see areas. Nothing is kept: a form asks again each time it is drawn, so an area retired a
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
     * The areas that are not retired, by name, which an event may be held in: the API offers no other.
     *
     * @return list<AreaSummary>|ShownRefusal
     */
    public function areas(): array|ShownRefusal
    {
        $areas = $this->api->listEventAreas(limit: self::MOST);

        return $areas instanceof Refusal ? $this->refusals->forPerson($areas, 'listEventAreas') : $areas->items;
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

    /**
     * The certifications the person may see that are not deleted, by name, which a course can grant or
     * require.
     *
     * @return list<Certification>|ShownRefusal
     */
    public function certifications(): array|ShownRefusal
    {
        $certifications = $this->api->listCertifications(limit: self::MOST);

        return $certifications instanceof Refusal ? $this->refusals->forPerson($certifications, 'listCertifications') : array_values(array_filter($certifications->items, static fn (Certification $certification): bool => $certification->retiredAt === null));
    }

    /**
     * The roster types a course can choose, in the order the server declares them.
     *
     * @return list<RosterType>|ShownRefusal
     */
    public function rosterTypes(): array|ShownRefusal
    {
        $types = $this->api->listRosterTypes();

        return $types instanceof Refusal ? $this->refusals->forPerson($types, 'listRosterTypes') : $types->items;
    }
}

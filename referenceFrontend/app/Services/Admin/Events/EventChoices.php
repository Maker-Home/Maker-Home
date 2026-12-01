<?php

declare(strict_types=1);

namespace App\Services\Admin\Events;

use App\ApiClient\ApiPool;
use App\ApiClient\Certification;
use App\ApiClient\CertificationList;
use App\ApiClient\Course;
use App\ApiClient\CourseList;
use App\ApiClient\EventCategoryHeading;
use App\ApiClient\EventCategoryHeadingList;
use App\ApiClient\PendingCall;
use App\ApiClient\Reference;
use App\ApiClient\ReferenceList;
use App\ApiClient\Refusal;
use App\ApiClient\RosterType;
use App\ApiClient\RosterTypeList;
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
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     */
    public function __construct(
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The areas that are not retired, by name, which an event may be held in: the API offers no other.
     *
     * @return list<Reference>|ShownRefusal
     */
    public function areas(): array|ShownRefusal
    {
        return $this->areasOf($this->pool->listEventAreas(limit: self::MOST)->answer());
    }

    /**
     * The areas from listEventAreas's answer, as {@see areas()} gives them, for a page that read it with others.
     *
     * @param  ReferenceList|Refusal  $areas  The answer.
     * @return list<Reference>|ShownRefusal
     */
    public function areasOf(ReferenceList|Refusal $areas): array|ShownRefusal
    {
        return $areas instanceof Refusal ? $this->refusals->forPerson($areas, 'listEventAreas') : $areas->items;
    }

    /**
     * The categories in use, by name.
     *
     * @return list<EventCategoryHeading>|ShownRefusal
     */
    public function categories(): array|ShownRefusal
    {
        return $this->categoriesOf($this->pool->listEventCategories(limit: self::MOST)->answer());
    }

    /**
     * The categories from listEventCategories's answer, as {@see categories()} gives them.
     *
     * @param  EventCategoryHeadingList|Refusal  $categories  The answer.
     * @return list<EventCategoryHeading>|ShownRefusal
     */
    public function categoriesOf(EventCategoryHeadingList|Refusal $categories): array|ShownRefusal
    {
        return $categories instanceof Refusal ? $this->refusals->forPerson($categories, 'listEventCategories') : $categories->items;
    }

    /**
     * The courses in use, by name.
     *
     * @return list<Course>|ShownRefusal
     */
    public function courses(): array|ShownRefusal
    {
        return $this->coursesOf($this->pool->listCourses(limit: self::MOST)->answer());
    }

    /**
     * The courses from listCourses's answer, as {@see courses()} gives them.
     *
     * @param  CourseList|Refusal  $courses  The answer.
     * @return list<Course>|ShownRefusal
     */
    public function coursesOf(CourseList|Refusal $courses): array|ShownRefusal
    {
        return $courses instanceof Refusal ? $this->refusals->forPerson($courses, 'listCourses') : $courses->items;
    }

    /**
     * The certifications the person may see that are not deleted, by name, which a course can grant or
     * require.
     *
     * @param  ?PendingCall<CertificationList>  $asked  The list, asked; null to read it here.
     * @return list<Certification>|ShownRefusal
     */
    public function certifications(?PendingCall $asked = null): array|ShownRefusal
    {
        $certifications = ($asked ?? $this->pool->listCertifications(limit: self::MOST))->answer();

        return $certifications instanceof Refusal ? $this->refusals->forPerson($certifications, 'listCertifications') : array_values(array_filter($certifications->items, static fn (Certification $certification): bool => $certification->retiredAt === null));
    }

    /**
     * The roster types a course can choose, in the order the server declares them.
     *
     * @param  ?PendingCall<RosterTypeList>  $asked  The list, asked; null to read it here.
     * @return list<RosterType>|ShownRefusal
     */
    public function rosterTypes(?PendingCall $asked = null): array|ShownRefusal
    {
        $types = ($asked ?? $this->pool->listRosterTypes())->answer();

        return $types instanceof Refusal ? $this->refusals->forPerson($types, 'listRosterTypes') : $types->items;
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\PermissionKey;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * The addresses a tab of Class demand leads a course's, a class's or a person's name to, for the person
 * who may open that page: a course's where they may open courses, a class's where they may see every
 * event, a person's where they may open people. A name with no address is drawn as plain words. A
 * record's name is not a control, so it is not drawn disabled (docs/codingStandards.md, Pages). And the
 * addresses a course's row of the Demand tab leads its numbers to (docs/design.md EVT-20): the people
 * interested in it, and its open offers to teach, for the person who may list each; a number with no
 * address is drawn disabled, since it is a control.
 */
final readonly class ClassDemandLinks
{
    /**
     * @param  CurrentPerson  $access  What the person may do.
     * @param  UrlGenerator  $urls  Each page's address.
     */
    public function __construct(private CurrentPerson $access, private UrlGenerator $urls) {}

    /**
     * The address of each course's page, by its id; none where the person may not open courses.
     *
     * @param  list<?string>  $courseIds  The courses a tab names, null for a row that names none.
     * @return array<string, string>
     */
    public function courses(array $courseIds): array
    {
        if (! $this->access->holds(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView)) {
            return [];
        }
        $links = [];
        foreach (array_filter($courseIds, static fn (?string $courseId): bool => $courseId !== null) as $courseId) {
            $links[$courseId] = $this->urls->route('admin.courses.show', ['courseId' => $courseId]);
        }

        return $links;
    }

    /**
     * The address of each class's page, by its id; none where the person may not see every event.
     *
     * @param  list<?string>  $eventIds  The classes a tab names, null for a row that names none.
     * @return array<string, string>
     */
    public function classes(array $eventIds): array
    {
        if (! $this->access->holds(PermissionKey::EventsEventViewAll)) {
            return [];
        }
        $links = [];
        foreach (array_filter($eventIds, static fn (?string $eventId): bool => $eventId !== null) as $eventId) {
            $links[$eventId] = $this->urls->route('admin.events.show', ['eventId' => $eventId]);
        }

        return $links;
    }

    /**
     * The address of the people interested in each course, by its id; none where the person may not list
     * the requests.
     *
     * @param  list<string>  $courseIds  The courses of the rows.
     * @return array<string, string>
     */
    public function interested(array $courseIds): array
    {
        return $this->narrowed($courseIds, PermissionKey::EventsClassRequestView, PermissionKey::EventsClassRequestMineView, 'admin.classDemand.requests');
    }

    /**
     * The address of each course's open offers to teach, by its id; none where the person may not list
     * the offers.
     *
     * @param  list<string>  $courseIds  The courses of the rows.
     * @return array<string, string>
     */
    public function offers(array $courseIds): array
    {
        return $this->narrowed($courseIds, PermissionKey::EventsTeachingOfferView, PermissionKey::EventsTeachingOfferMineView, 'admin.classDemand.offers');
    }

    /**
     * The address of each person's page, by their id; none where the person may not open people.
     *
     * @param  list<?string>  $personIds  The people a tab names, null for a row that names nobody.
     * @return array<string, string>
     */
    public function people(array $personIds): array
    {
        if (! $this->access->holds(PermissionKey::MembersPersonView)) {
            return [];
        }
        $links = [];
        foreach (array_filter($personIds, static fn (?string $personId): bool => $personId !== null) as $personId) {
            $links[$personId] = $this->urls->route('admin.people.show', ['personId' => $personId]);
        }

        return $links;
    }

    /**
     * A tab's address narrowed to each course, by its id; none where the person does not hold its permission.
     *
     * @param  list<string>  $courseIds  The courses.
     * @param  PermissionKey  $permission  The permission the tab asks.
     * @param  string  $route  The tab's route.
     * @return array<string, string>
     */
    private function narrowed(array $courseIds, PermissionKey $permission, string $route): array
    {
        if (! $this->access->holds($permission)) {
            return [];
        }
        $links = [];
        foreach ($courseIds as $courseId) {
            $links[$courseId] = $this->urls->route($route, ['courseId' => $courseId]);
        }

        return $links;
    }
}

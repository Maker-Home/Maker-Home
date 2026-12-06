<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * The addresses a tab of Class demand leads a course's, a class's or a person's name to, for the person
 * who may open that page: a course's where they may open courses, a class's where they may see every
 * event, a person's where they may open people. A name with no address is drawn as plain words. A
 * record's name is not a control, so it is not drawn disabled (docs/codingStandards.md, Pages).
 */
final readonly class ClassDemandLinks
{
    /**
     * @param  CurrentPerson  $access  What the person may do.
     * @param  UrlGenerator  $urls  Each page's address.
     */
    public function __construct(private CurrentPerson $access, private UrlGenerator $urls) {}

    /**
     * The address of each course's page, by its id; none where the person may not open courses: the page's
     * readCourse is public, and answers what an admin's page draws only to a holder of what
     * readCourseNeighbors asks.
     *
     * @param  list<?string>  $courseIds  The courses a tab names, null for a row that names none.
     * @return array<string, string>
     */
    public function courses(array $courseIds): array
    {
        if (! $this->access->mayCall('readCourseNeighbors')) {
            return [];
        }
        $links = [];
        foreach (array_filter($courseIds, static fn (?string $courseId): bool => $courseId !== null) as $courseId) {
            $links[$courseId] = $this->urls->route('admin.courses.show', ['courseId' => $courseId]);
        }

        return $links;
    }

    /**
     * The address of each class's page, by its id; none where the person may not see every event: the
     * page's readEvent is public, and answers what an admin's page draws only to a holder of what
     * readEventNeighbors asks.
     *
     * @param  list<?string>  $eventIds  The classes a tab names, null for a row that names none.
     * @return array<string, string>
     */
    public function classes(array $eventIds): array
    {
        if (! $this->access->mayCall('readEventNeighbors')) {
            return [];
        }
        $links = [];
        foreach (array_filter($eventIds, static fn (?string $eventId): bool => $eventId !== null) as $eventId) {
            $links[$eventId] = $this->urls->route('admin.events.show', ['eventId' => $eventId]);
        }

        return $links;
    }

    /**
     * The address of each person's page, by their id; left out where the signed-in person may not open that person's page ({@see CurrentPerson::mayOpenPerson()}).
     *
     * @param  list<?string>  $personIds  The people a tab names, null for a row that names nobody.
     * @return array<string, string>
     */
    public function people(array $personIds): array
    {
        $links = [];
        foreach (array_filter($personIds, fn (?string $personId): bool => $personId !== null && $this->access->mayOpenPerson($personId)) as $personId) {
            $links[$personId] = $this->urls->route('admin.people.show', ['personId' => $personId]);
        }

        return $links;
    }
}

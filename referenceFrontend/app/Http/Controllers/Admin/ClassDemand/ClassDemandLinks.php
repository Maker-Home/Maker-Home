<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\PermissionKey;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * The addresses a tab of Class demand leads a course's or a class's name to, for the person who may open
 * that page: a course's where they may open courses, a class's where they may see every event. A name
 * with no address is drawn as plain words. A record's name is not a control, so it is not drawn disabled
 * (docs/codingStandards.md, Pages).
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
        if (! $this->access->holds(PermissionKey::EventsCourseView)) {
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
}

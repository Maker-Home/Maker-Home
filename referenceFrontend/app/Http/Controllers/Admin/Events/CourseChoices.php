<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CourseList;
use App\ApiClient\PermissionKey;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\RecordChoices;

/**
 * The courses the list of events and the list of people are filtered by (docs/design.md ADM-1, listCourses):
 * the API's, asked only of a person who may see courses, up to the largest page it gives.
 */
final readonly class CourseChoices implements RecordChoices
{
    /** The most courses offered: the largest page the API gives. */
    private const int COURSES = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
    ) {}

    /**
     * The courses, each name by its id.
     *
     * @return ?array<string, string> Null where the person may not see courses, or the API refused.
     */
    #[\Override]
    public function choices(): ?array
    {
        if (! $this->access->holds(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView)) {
            return null;
        }
        $courses = $this->api->listCourses(limit: self::COURSES);
        if (! $courses instanceof CourseList) {
            return null;
        }
        $choices = [];
        foreach ($courses->items as $course) {
            $choices[$course->id] = $course->name;
        }

        return $choices;
    }
}

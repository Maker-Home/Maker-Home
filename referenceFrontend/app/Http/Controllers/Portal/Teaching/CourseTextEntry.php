<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\Course;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * Edit the course among a class's card's rare acts ({@see ShowTeachingCard}): the address of the page where
 * a course's instructors change its description and picture ({@see ShowCourseText}), opened from the card,
 * and whether the person may use it. Only a person on the course's list of instructors may: the course's
 * own answer says so (`yours.instructor`), so the card reads the course, the one call it adds. Where the
 * course cannot be read the act is drawn disabled too. A general event has no course, and no such act.
 */
final readonly class CourseTextEntry
{
    /**
     * @param  ApiClient  $api  The API, for the class's course.
     * @param  UrlGenerator  $urls  The page's address.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
    ) {}

    /**
     * The act for a class; null for a general event.
     *
     * @param  CalendarEvent  $event  The class, as the card read it.
     * @return ?array{address: string, allowed: bool} Where the act leads, and whether the person may use it.
     */
    public function of(CalendarEvent $event): ?array
    {
        $courseId = $event->course?->id;
        if ($courseId === null) {
            return null;
        }
        $course = $this->api->readCourse($courseId);

        return [
            'address' => $this->urls->route('portal.teaching.courses.text', ['courseId' => $courseId, ShowCourseText::FROM_EVENT => $event->id]),
            'allowed' => $course instanceof Course && $course->yours?->instructor !== null,
        ];
    }
}

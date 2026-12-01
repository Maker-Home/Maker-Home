<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEvent;
use App\ApiClient\Course;
use App\ApiClient\PendingCall;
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
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  UrlGenerator  $urls  The page's address.
     */
    public function __construct(
        private ApiPool $pool,
        private UrlGenerator $urls,
    ) {}

    /**
     * The class's course, added to the request's pool, as {@see of()} reads it; null for a general event.
     *
     * @param  CalendarEvent  $event  The class, as the card read it.
     * @return ?PendingCall<Course>
     */
    public function ask(CalendarEvent $event): ?PendingCall
    {
        return $event->course === null ? null : $this->pool->readCourse($event->course->id);
    }

    /**
     * The act for a class; null for a general event.
     *
     * @param  CalendarEvent  $event  The class, as the card read it.
     * @param  ?PendingCall<Course>  $asked  Its course, asked ({@see ask()}); null to read it here.
     * @return ?array{address: string, allowed: bool} Where the act leads, and whether the person may use it.
     */
    public function of(CalendarEvent $event, ?PendingCall $asked = null): ?array
    {
        $courseId = $event->course?->id;
        if ($courseId === null) {
            return null;
        }
        $course = ($asked ?? $this->pool->readCourse($courseId))->answer();

        return [
            'address' => $this->urls->route('portal.teaching.courses.text', ['courseId' => $courseId, ShowCourseText::FROM_EVENT => $event->id]),
            'allowed' => $course instanceof Course && $course->yours?->instructor !== null,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\CalendarEvent;
use App\ApiClient\Course;
use App\ApiClient\EventType;
use App\ApiClient\PayShare;

/**
 * What the Instructor pay card of a course's page and of a class's page draws (docs/design.md INS-3):
 * the arrangement in one line ({@see PayArrangementWords}), whether a class follows its course, and, for
 * a class taught by more than one, each instructor's percent and whether they are equal parts. It is drawn
 * only where the answer the page already read carries the arrangement, which the API gives only to a person
 * who may read the pay of instructors, and on an event only for a class. The card draws no press: the
 * arrangement is set in the course's or the class's Edit ({@see InstructorPayGroup}).
 */
final readonly class InstructorPayCard
{
    /**
     * The card of a course's page.
     *
     * @param  Course  $course  The course, as readCourse answered it.
     * @return ?array{line: string, fromCourse: bool, shares: list<PayShare>, sharesEqual: bool} Null where the card is not drawn.
     */
    public function ofCourse(Course $course): ?array
    {
        if ($course->payArrangement === null) {
            return null;
        }

        return [
            'line' => PayArrangementWords::line($course->payArrangement),
            'fromCourse' => false,
            'shares' => [],
            'sharesEqual' => false,
        ];
    }

    /**
     * The card of an event's page.
     *
     * @param  CalendarEvent  $event  The event, as readEvent answered it.
     * @return ?array{line: string, fromCourse: bool, shares: list<PayShare>, sharesEqual: bool} Null where the card is not drawn.
     */
    public function ofEvent(CalendarEvent $event): ?array
    {
        $arrangement = $event->payArrangement;
        if ($arrangement === null || $event->type !== EventType::ClassValue) {
            return null;
        }
        $several = count($arrangement->shares) > 1;

        return [
            'line' => PayArrangementWords::line($arrangement),
            'fromCourse' => $arrangement->fromCourse,
            'shares' => $several ? $arrangement->shares : [],
            'sharesEqual' => $several && $arrangement->sharesEqual,
        ];
    }
}

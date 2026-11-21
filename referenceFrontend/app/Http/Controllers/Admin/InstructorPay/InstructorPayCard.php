<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\CalendarEvent;
use App\ApiClient\Course;
use App\ApiClient\EventType;
use App\ApiClient\PayShare;
use App\ApiClient\PermissionKey;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * What the Instructor pay card of a course's page and of a class's page draws (docs/design.md INS-3):
 * the arrangement in one line ({@see PayArrangementWords}), whether a class follows its course, and, for
 * a class taught by more than one, each instructor's percent and whether they are equal parts. It is drawn
 * only where the answer the page already read carries the arrangement, which the API gives only to a person
 * who may read the pay of instructors, and on an event only for a class. Edit, the form's address, is not
 * given on a class once the class is canceled or its attendance submitted, and neither is the address of
 * Use the course's, which is given only where a class of a course has an arrangement of its own. Each is
 * drawn disabled for a person who may not set the arrangement (`mayChange`). `etag` is the course's or the
 * class's, as the page read it, which Use the course's sends back (App\Support\Admin\RecordTags). A
 * change of the arrangement moves that tag, so Edit's save and Use the course's redraw the card with every
 * other part of the page whose form carries that tag: App\Http\Controllers\Admin\Courses\ShowCourse::PAY_SAVED
 * on a course's page (`ofCourse`), App\Http\Controllers\Admin\Events\ShowEvent::PAY_SAVED on a class's.
 */
final readonly class InstructorPayCard
{
    /** The name of the Use the course's box's form, as its refusal names it. */
    public const string CLEAR_FORM = 'clearPayArrangement';

    /**
     * @param  CurrentPerson  $access  What the person may do.
     * @param  UrlGenerator  $urls  The form's address and the box's.
     */
    public function __construct(
        private CurrentPerson $access,
        private UrlGenerator $urls,
    ) {}

    /**
     * The card of a course's page.
     *
     * @param  Course  $course  The course, as readCourse answered it.
     * @return ?array{line: string, fromCourse: bool, shares: list<PayShare>, sharesEqual: bool, edit: ?string, clear: ?string, mayChange: bool, etag: string, ofCourse: bool} Null where the card is not drawn.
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
            'edit' => $this->urls->route('admin.courses.payArrangement.edit', ['courseId' => $course->id]),
            'clear' => null,
            'mayChange' => $this->access->holds(PermissionKey::MoneyPayArrangementSet),
            'etag' => $course->etag,
            'ofCourse' => true,
        ];
    }

    /**
     * The card of an event's page.
     *
     * @param  CalendarEvent  $managed  The event, as readEvent answered it.
     * @return ?array{line: string, fromCourse: bool, shares: list<PayShare>, sharesEqual: bool, edit: ?string, clear: ?string, mayChange: bool, etag: string, ofCourse: bool} Null where the card is not drawn.
     */
    public function ofEvent(CalendarEvent $managed): ?array
    {
        $arrangement = $managed->payArrangement;
        $event = $managed;
        if ($arrangement === null || $event->type !== EventType::ClassValue) {
            return null;
        }
        $changes = $event->cancellation === null && $event->attendanceSubmittedAt === null;
        $several = count($arrangement->shares) > 1;

        return [
            'line' => PayArrangementWords::line($arrangement),
            'fromCourse' => $arrangement->fromCourse,
            'shares' => $several ? $arrangement->shares : [],
            'sharesEqual' => $several && $arrangement->sharesEqual,
            'edit' => $changes ? $this->urls->route('admin.events.payArrangement.edit', ['eventId' => $event->id]) : null,
            'clear' => $changes && $event->course !== null && $arrangement->type !== null && ! $arrangement->fromCourse ? $this->urls->route('admin.events.payArrangement.clear', ['eventId' => $event->id]) : null,
            'mayChange' => $this->access->holds(PermissionKey::MoneyPayArrangementSet),
            'etag' => $event->etag,
            'ofCourse' => false,
        ];
    }
}

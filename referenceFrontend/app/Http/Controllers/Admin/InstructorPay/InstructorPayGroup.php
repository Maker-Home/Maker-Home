<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\CalendarEvent;
use App\ApiClient\Course;
use App\ApiClient\EventType;
use App\ApiClient\PayShare;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\NoPermission;

/**
 * What the group Instructor pay of a course's Edit and of a class's Edit draws (docs/design.md INS-3,
 * admin/instructorPay/fields.blade.php). It is drawn only where the answer the form read carries the
 * arrangement, which the API gives only to a person who may read the pay of instructors, and on an event
 * only for a class that is not canceled. Once a class's attendance is submitted its pay no longer changes,
 * with one exception (INS-3): where none was set then, it is set once, so the group is drawn for that alone,
 * with no From the course, since a course's arrangement never reaches a class already submitted, and with
 * the line that says it is set once ({@see PayArrangementWords::SET_ONCE}). It is filled from the arrangement in force, a class's course's where the class has none of
 * its own, and a flat fee for the class where nothing is set. A class's group opens with From the course,
 * ticked while the class follows its course, and a class taught by more than one has a percent for each
 * instructor, filled with the shares in force. It is drawn
 * disabled, with the kit's sentence, for a person who may not set the arrangement
 * (`setCoursePayArrangement`, `setEventPayArrangement`), so none of it is sent.
 */
final readonly class InstructorPayGroup
{
    /**
     * @param  CurrentPerson  $access  Whether the person may set the arrangement.
     * @param  OrganizationTime  $organization  The organization's currency.
     */
    public function __construct(
        private CurrentPerson $access,
        private OrganizationTime $organization,
    ) {}

    /**
     * The group of a course's Edit.
     *
     * @param  Course  $course  The course, as readCourse answered it.
     * @return ?array{drawn: array{type: string, flatAmount: string, hourlyAmount: string, perAttendeeAmount: string, per: string, hours: string, percent: string, materialsFeeCounts: bool}, shares: list<array{personId: string, name: string, percent: string}>, fromCourse: ?bool, signature: string, currency: string, whyOff: ?string, once: bool} Null where it is not drawn.
     */
    public function ofCourse(Course $course): ?array
    {
        if ($course->payArrangement === null) {
            return null;
        }

        return $this->group(PayArrangementInput::drawn($course->payArrangement), [], null, false, 'setCoursePayArrangement');
    }

    /**
     * The group of an event's Edit.
     *
     * @param  CalendarEvent  $event  The event, as readEvent answered it.
     * @return ?array{drawn: array{type: string, flatAmount: string, hourlyAmount: string, perAttendeeAmount: string, per: string, hours: string, percent: string, materialsFeeCounts: bool}, shares: list<array{personId: string, name: string, percent: string}>, fromCourse: ?bool, signature: string, currency: string, whyOff: ?string, once: bool} Null where it is not drawn.
     */
    public function ofEvent(CalendarEvent $event): ?array
    {
        $arrangement = $event->payArrangement;
        $submitted = $event->attendanceSubmittedAt !== null;
        if ($arrangement === null || $event->type !== EventType::ClassValue || $event->cancellation !== null || ($submitted && $arrangement->type !== null)) {
            return null;
        }
        $shares = array_map(static fn (PayShare $share): array => ['personId' => $share->personId, 'name' => $share->name, 'percent' => (string) $share->percent], $arrangement->shares);

        return $this->group(PayArrangementInput::drawn($arrangement), count($shares) > 1 ? $shares : [], $submitted ? null : $arrangement->fromCourse, $submitted, 'setEventPayArrangement');
    }

    /**
     * Whether the person may change the group of a record's Edit that draws it, which keeps that Edit
     * enabled for them.
     *
     * @param  ?array{whyOff: ?string}  $group  The group; null where it is not drawn.
     */
    public static function mayChange(?array $group): bool
    {
        return $group !== null && $group['whyOff'] === null;
    }

    /**
     * The group, with the signature of what it draws.
     *
     * @param  array{type: string, flatAmount: string, hourlyAmount: string, perAttendeeAmount: string, per: string, hours: string, percent: string, materialsFeeCounts: bool}  $drawn  Its fields.
     * @param  list<array{personId: string, name: string, percent: string}>  $shares  Each instructor's percent; empty where one teaches it, or for a course.
     * @param  ?bool  $fromCourse  Whether a class follows its course; null for a course, and for a class submitted with none set.
     * @param  bool  $once  Whether it is the one set of a class submitted with none set.
     * @param  string  $operation  The operation that sets it, by its id, which enables it.
     * @return array{drawn: array{type: string, flatAmount: string, hourlyAmount: string, perAttendeeAmount: string, per: string, hours: string, percent: string, materialsFeeCounts: bool}, shares: list<array{personId: string, name: string, percent: string}>, fromCourse: ?bool, signature: string, currency: string, whyOff: ?string, once: bool}
     */
    private function group(array $drawn, array $shares, ?bool $fromCourse, bool $once, string $operation): array
    {
        // Where the organization's currency cannot be read the group is drawn disabled, saying so, and none of it is sent.
        $currency = $this->organization->currency();

        return [
            'drawn' => $drawn,
            'shares' => $shares,
            'fromCourse' => $fromCourse,
            'signature' => PayArrangementInput::drawnSignature($drawn, $shares, $fromCourse === true),
            'currency' => $currency instanceof ShownRefusal ? '' : $currency,
            'whyOff' => match (true) {
                ! $this->access->mayCall($operation) => NoPermission::WORDS,
                $currency instanceof ShownRefusal => $currency->message,
                default => null,
            },
            'once' => $once,
        ];
    }
}

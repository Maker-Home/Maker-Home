<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarNamed;
use App\ApiClient\Course;
use App\ApiClient\EventRange;
use App\ApiClient\EventRangeCounts;
use App\Http\Controllers\Admin\Events\EventInput;
use App\Support\Admin\FormFaults;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * What the views of an event's fields share as they are drawn (admin/events/facts.blade.php, with
 * admin/events/whoCanAttend.blade.php and admin/events/registrationAndPrices.blade.php): the value a field
 * stands at, as typed after a refusal or as the record holds it ({@see now()}), and, where the course is
 * chosen on the form, which choice of course each group of fields is shown for ({@see courseChoice()}). A
 * view that draws one section alone takes these from here, so it shows and hides its fields as the form
 * that draws every section does. It also says which events of a run the choice of range is drawn with
 * ({@see rangeChosen()}), which the buttons and lines that follow that choice are drawn by.
 */
final class EventDetailsDrawn
{
    /**
     * The value a field stands at: as it was typed where the form was sent back refused and kept what was
     * typed, and otherwise as the record holds it, by the field's dotted name.
     *
     * @param  Request  $request  The page's request, with what the form's last sending left.
     * @param  FormFaults  $faults  The page's faults, which name the form sent back.
     * @param  string  $form  The form's name.
     * @param  bool  $typedKept  Whether the refusal kept what was typed.
     * @param  array<string, string>  $values  Each field's value as the record holds it.
     * @return \Closure(string): string
     */
    public static function now(Request $request, FormFaults $faults, string $form, bool $typedKept, array $values): \Closure
    {
        $refused = $faults->form === $form && $typedKept;

        return static function (string $field) use ($request, $refused, $values): string {
            if (! $refused) {
                return $values[$field] ?? '';
            }
            $old = $request->old($field);

            return is_scalar($old) ? (string) $old : '';
        };
    }

    /**
     * Which choice of course each group of fields is shown for, where the course is chosen on the form: a
     * class's facts and prices while its course is chosen, a general event's while none is, and the line
     * that says another course's are its own while another is. Each rule is null where the course is not
     * chosen on the form, and the group is then always drawn.
     *
     * @param  ?CalendarEvent  $class  The class drawn, as the API answered it; null for a general event or a new one.
     * @param  Course|ShownRefusal|null  $classCourse  The class's course, or the course scheduled, as readCourse answered it.
     * @param  ?CalendarNamed  $keptCourse  The course the event names already.
     * @param  bool  $courseFixed  Whether the course is drawn as words, as a published event's is.
     * @param  bool  $courseKnown  Whether the course is known as the form is drawn, and sent hidden.
     * @param  ?string  $courseLeftLabel  What the course's empty choice says; null where it has none.
     * @param  string  $type  The type of event drawn or started from (EventInput::TYPE), or empty.
     * @param  list<string>  $offeredCourseIds  The courses offered, by id.
     * @return array{chosen: bool, classCourseId: ?string, classPricesWhen: ?string, ownPricesWhen: ?string, courseLineWhen: ?string}
     */
    public static function courseChoice(?CalendarEvent $class, Course|ShownRefusal|null $classCourse, ?CalendarNamed $keptCourse, bool $courseFixed, bool $courseKnown, ?string $courseLeftLabel, string $type, array $offeredCourseIds): array
    {
        $chosen = ! ($courseFixed && $keptCourse !== null) && ! $courseKnown;
        $leftIsClass = $courseLeftLabel !== null && $type === EventInput::CLASS_TYPE;
        $leftIsGeneral = $courseLeftLabel !== null && $type !== EventInput::CLASS_TYPE;
        $classCourseId = match (true) {
            $classCourse instanceof Course => $classCourse->id,
            $class?->course !== null => $class->course->id,
            default => $keptCourse?->id,
        };
        $otherCourses = array_values(array_filter($offeredCourseIds, static fn (string $courseId): bool => $courseId !== $classCourseId));

        return [
            'chosen' => $chosen,
            'classCourseId' => $classCourseId,
            'classPricesWhen' => $chosen && $classCourseId !== null ? 'courseId:'.($leftIsClass ? ' ' : '').$classCourseId : null,
            'ownPricesWhen' => $chosen ? 'courseId:'.($leftIsGeneral ? ' ' : '').EventInput::NO_COURSE : null,
            'courseLineWhen' => $chosen && $otherCourses !== [] ? 'courseId:'.implode(' ', $otherCourses) : null,
        ];
    }

    /**
     * The range a form's choice of which events of a run is drawn with (admin/events/rangeChoice.blade.php):
     * the one sent where the form came back refused, else This event; null where the one it would be is
     * disabled, since a choice that would change no event is drawn with none chosen.
     *
     * @param  Request  $request  The page's request, with what the form's last sending left.
     * @param  EventRangeCounts  $ranges  The ranges the event's read answered.
     * @param  FormFaults  $faults  The page's faults, which name the form sent back.
     * @param  string  $form  The form's name.
     * @param  bool  $thisEventOpen  Whether This event is offered whatever its count.
     */
    public static function rangeChosen(Request $request, EventRangeCounts $ranges, FormFaults $faults, string $form, bool $thisEventOpen = false): ?string
    {
        $counts = [
            EventRange::ThisEvent->value => $ranges->thisEvent,
            EventRange::ThisAndFollowing->value => $ranges->thisAndFollowing,
            EventRange::AllEvents->value => $ranges->allEvents,
        ];
        $sent = $faults->form === $form ? $request->old(EventInput::RANGE) : null;
        $chosen = is_string($sent) && isset($counts[$sent]) ? $sent : EventRange::ThisEvent->value;
        $count = $counts[$chosen];
        $off = $count !== null && $count->events === 0 && ! ($thisEventOpen && $chosen === EventRange::ThisEvent->value);

        return $off ? null : $chosen;
    }

    /**
     * The course the form's choice of course is drawn with: the one the field stands at where the choice
     * offers it, else the choice's first option, the empty one where it has one and None otherwise.
     *
     * @param  string  $now  The value the field stands at ({@see now()}).
     * @param  ?string  $courseLeftLabel  What the course's empty choice says; null where it has none.
     * @param  list<string>  $offeredCourseIds  The courses offered, by id.
     */
    public static function courseNow(string $now, ?string $courseLeftLabel, array $offeredCourseIds): string
    {
        $first = $courseLeftLabel !== null ? '' : EventInput::NO_COURSE;
        $offered = $now === EventInput::NO_COURSE || ($now === '' && $courseLeftLabel !== null) || in_array($now, $offeredCourseIds, true);

        return $offered ? $now : $first;
    }
}

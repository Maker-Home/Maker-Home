<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarNamed;
use App\ApiClient\Course;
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
 * that draws every section does.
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
}

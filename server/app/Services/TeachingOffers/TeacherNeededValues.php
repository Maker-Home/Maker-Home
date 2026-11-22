<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Services\ClassDemand\ClassDemand;
use App\Services\Events\EventDays;
use App\Services\Events\EventRules;
use App\Support\Hooks\HookAnnouncement;
use App\Support\System\SystemSettings;

/**
 * What a notice of a teacher being needed says (docs/design.md EVT-18, SLK-5, SLK-8, SLK-9): the course's
 * name, and how many people want it, or the class's title and day, and the address of the page of classes,
 * where an instructor signs in and offers to teach. Both the notice to the course's instructors and the
 * post to the channels an admin chose read them here, so the two say the same. The hook is read as it
 * stands now: a retired course, a course that needs no teacher any more, or a class that needs none, gives
 * nothing to say. The demand is a number and names nobody who asked.
 */
final readonly class TeacherNeededValues
{
    /** The parameter that names the course. */
    public const string COURSE = 'course';

    /** The parameter that gives how many people want the course. */
    public const string WANTED = 'wanted';

    /** The parameter that names the class. */
    public const string CLASS_TITLE = 'class';

    /** The parameter that gives the class's first day. */
    public const string DAY = 'day';

    /** The parameter that gives the address of the page where an instructor offers to teach. */
    public const string LINK = 'link';

    /** The path of the page of classes on the member's side, which lists what needs a teacher, under the frontend's address. */
    public const string BOARD_PATH = '/portal/classes';

    /** How a day is written in the notice. */
    private const string DAY_WORDS = 'l, F j, Y';

    /**
     * @param  TeacherNeeds  $needs  Whether the class still needs a teacher, and its first start.
     * @param  ClassDemand  $demand  How many people want the course.
     * @param  EventRules  $rules  The class's title.
     * @param  EventDays  $days  The organization's time of a moment.
     * @param  SettingsReader  $settings  The frontend's address.
     */
    public function __construct(
        private TeacherNeeds $needs,
        private ClassDemand $demand,
        private EventRules $rules,
        private EventDays $days,
        private SettingsReader $settings,
    ) {}

    /**
     * The course the hook names and what its notice says, while the course or the class still needs a
     * teacher; null when there is nothing to say.
     *
     * @param  HookAnnouncement  $hook  The hook `course.teacherNeeded` or `event.teacherNeeded`.
     * @param  string  $key  The notification's key, for the error.
     * @return ?array{0: Course, 1: array<string, string>} The course, and the values by parameter.
     *
     * @throws \LogicException When the hook names no course.
     */
    public function of(HookAnnouncement $hook, string $key): ?array
    {
        $courseId = $hook->ids['courseId'] ?? throw new \LogicException("The hook {$hook->name->value} names no course, so the notification {$key} has nothing to say.");
        $course = Course::query()->where('public_id', $courseId)->first();
        if ($course === null) {
            return null;
        }
        $values = [self::COURSE => $course->name, self::LINK => $this->link()];
        if ($hook->name === HookName::EventTeacherNeeded) {
            $event = Event::query()->where('public_id', (string) ($hook->ids['eventId'] ?? ''))->first();
            if ($event === null || ! $this->needs->classNeedsOne($event)) {
                return null;
            }
            $first = $this->needs->firstStart($event);
            $values[self::CLASS_TITLE] = $this->rules->one($event)->title;
            $values[self::DAY] = $first === null ? 'a day still to be set' : $this->days->local($first)->format(self::DAY_WORDS);
        } else {
            $demand = $this->demand->of([$course])[$course->id] ?? null;
            if ($demand === null || ! $demand->needsTeacher || $course->retired_at !== null) {
                return null;
            }
            $values[self::WANTED] = (string) $demand->total;
        }

        return [$course, $values];
    }

    /**
     * The address of the page of classes; empty while the frontend's address is not set.
     */
    private function link(): string
    {
        $address = rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/');

        return $address === '' ? '' : $address.self::BOARD_PATH;
    }
}

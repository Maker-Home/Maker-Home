<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Contracts\EventGround\CourseInstructorList;
use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\ClassDemand\ClassDemand;
use App\Services\Events\EventDays;
use App\Services\Events\EventRules;
use App\Services\Notifications\NoticeValues;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\System\SystemSettings;

/**
 * Who is told that a course or a class needs a teacher (docs/design.md EVT-18, W-51, NTF-1): each person on
 * the list of instructors of the course the hook `course.teacherNeeded` or `event.teacherNeeded` names who
 * is active for it (CERT-11), by the channels each chose, with the course's name and how many people want it, or the class's title and
 * day, and the address of the page where they offer to teach. The demand is a number and names nobody who
 * asked. The notice is sent after the hook, so what it names is read as it stands now: nobody is told of a
 * course or a class that needs no teacher any more.
 */
final readonly class InstructorsOfTeacherNeeded implements NotificationReceivers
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

    /** The path of the page of what needs a teacher on the member's side, under the frontend's address. */
    public const string BOARD_PATH = '/portal/teaching';

    /** How a day is written in the notice. */
    private const string DAY_WORDS = 'l, F j, Y';

    /**
     * @param  CourseInstructorList  $courseInstructors  Who on the course's list is active for it.
     * @param  TeacherNeeds  $needs  Whether the class still needs a teacher, and its first start.
     * @param  ClassDemand  $demand  How many people want the course.
     * @param  EventRules  $rules  The class's title.
     * @param  EventDays  $days  The organization's time of a moment.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     * @param  SettingsReader  $settings  The frontend's address.
     */
    public function __construct(
        private CourseInstructorList $courseInstructors,
        private TeacherNeeds $needs,
        private ClassDemand $demand,
        private EventRules $rules,
        private EventDays $days,
        private NoticeValues $values,
        private SettingsReader $settings,
    ) {}

    /**
     * Each of the course's active instructors, while the course or the class still needs a teacher.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \LogicException When the hook names no course.
     */
    #[\Override]
    public function targets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $courseId = $hook->ids['courseId'] ?? throw new \LogicException("The hook {$hook->name->value} names no course, so the notification {$entry->key} has nobody to tell.");
        $course = Course::query()->where('public_id', $courseId)->first();
        if ($course === null) {
            return [];
        }
        $values = [self::COURSE => $course->name, self::LINK => rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/').self::BOARD_PATH];
        if ($hook->name === HookName::EventTeacherNeeded) {
            $event = Event::query()->where('public_id', (string) ($hook->ids['eventId'] ?? ''))->first();
            if ($event === null || ! $this->needs->classNeedsOne($event)) {
                return [];
            }
            $first = $this->needs->firstStart($event);
            $values[self::CLASS_TITLE] = $this->rules->one($event)->title;
            $values[self::DAY] = $first === null ? 'a day still to be set' : $this->days->local($first)->format(self::DAY_WORDS);
        } else {
            $demand = $this->demand->of([$course])[$course->id] ?? null;
            if ($demand === null || ! $demand->needsTeacher || $course->retired_at !== null) {
                return [];
            }
            $values[self::WANTED] = (string) $demand->total;
        }
        $targets = [];
        foreach (Person::query()->whereKey($this->courseInstructors->activeInstructorsOf($course->id))->orderBy('id')->get()->all() as $person) {
            $targets[] = new NotificationTarget(Recipient::person($person), [...$this->values->of($person, $hook), ...$values]);
        }

        return $targets;
    }
}

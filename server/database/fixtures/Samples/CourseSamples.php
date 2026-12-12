<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\SettingsReader;
use App\Enums\Courses\InstructorEditableField;
use App\Enums\Courses\RosterScope;
use App\Enums\Events\AgeLine;
use App\Enums\Events\EventAudience;
use App\Models\Courses\Course;
use App\Services\Courses\CourseEditableFields;
use App\Services\Courses\Courses;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Courses\EditableFieldItem;
use App\Support\Courses\NewCourse;
use App\Support\Events\EventDetails;
use App\Support\Events\PricingLevelInput;
use App\Support\Events\RosterTypes;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\System\SystemSettings;

/**
 * The third chapter of the sample set: the courses, each with its description, prices, length, seats
 * and age lines. A course is found by its name among those in use, or among the courses the set's events
 * already name, which a retired one is; one that is not there is made, with the roster type and the roster
 * scope the set gives it, or the standard roster seen by those registered. A course the set retires is retired once the walk is past its last class.
 */
final readonly class CourseSamples implements SampleChapter
{
    /** The roster type of each course that does not take the standard roster, by its key in {@see SampleSetWords::COURSES}. */
    private const array ROSTER_TYPES = ['newMemberOrientation' => 'onboarding'];

    /**
     * The roster scope of each course whose instructors see more than the people registered for their
     * classes, by its key in {@see SampleSetWords::COURSES}: the orientation's see every member who has
     * not completed it (EVT-1).
     *
     * @var array<string, RosterScope>
     */
    private const array ROSTER_SCOPES = ['newMemberOrientation' => RosterScope::NotCompleted];

    /**
     * The fields of a person each course lets its instructors set for its students, by its key in
     * {@see SampleSetWords::COURSES}: the orientation's take the private photo and confirm the date of
     * birth and the emergency contact (EVT-1).
     *
     * @var array<string, list<InstructorEditableField>>
     */
    private const array EDITABLE_FIELDS = ['newMemberOrientation' => [InstructorEditableField::PrivatePhoto, InstructorEditableField::DateOfBirth, InstructorEditableField::EmergencyContact]];

    /**
     * @param  Courses  $courses  The courses.
     * @param  SampleEventsFound  $found  The set's events there already.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  CourseEditableFields  $editable  The fields each course lets its instructors set.
     */
    public function __construct(
        private Courses $courses,
        private SampleEventsFound $found,
        private SettingsReader $settings,
        private CourseEditableFields $editable,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'courses';
    }

    /**
     * What the chapter holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'courses';
    }

    /**
     * Find or make every course.
     *
     * @param  SampleContext  $context  The load.
     *
     * @throws \LogicException When the courses refuse one.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        $named = [];
        foreach (AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->courses->page($page)) as $course) {
            if (in_array($course->name, array_column(SampleSetWords::COURSES, 0), true)) {
                $named[] = $course->id;
            }
        }
        foreach ($this->found->byTitle($context->categories) as $events) {
            foreach ($events as $found) {
                if ($found['event']->course_id !== null) {
                    $named[] = $found['event']->course_id;
                }
            }
        }
        $byName = [];
        foreach ($this->courses->getByKeys(array_values(array_unique($named))) as $details) {
            $byName[$details->name] ??= $details;
        }
        $made = 0;
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        foreach (SampleSetWords::COURSES as $key => [$name, $description, $member, $nonmember, $materials, $minutes, $seats, $lines]) {
            if (isset($byName[$name])) {
                $context->courses[$key] = $byName[$name];
                $this->listEditable($key, $this->courses->record($byName[$name]->id));

                continue;
            }
            $levels = self::levelsOf(SampleSetWords::COURSE_LEVELS[$key] ?? [[null, null, $member, $nonmember, $materials, null]], $currency);
            $course = $this->courses->create(new NewCourse(
                $name,
                $description,
                $levels,
                $minutes * 60,
                // A course whose levels have numbers limits its seats by them alone.
                EventDetails::limitedByLevels($levels) ? null : $seats,
                array_map(static fn (int $from, string $line): array => ['fromAge' => $from, 'line' => AgeLine::from($line)], array_keys($lines), $lines),
                ...self::rulesOf($context, $key),
                rosterType: self::ROSTER_TYPES[$key] ?? RosterTypes::STANDARD,
                rosterScope: self::ROSTER_SCOPES[$key] ?? RosterScope::Registered,
            ));
            if ($course instanceof Refusal) {
                throw new \LogicException("The sample course {$name} was refused: {$course->devMessage}");
            }
            $context->courses[$key] = $this->courses->find($course->public_id) ?? throw new \LogicException('A course made is found.');
            $this->listEditable($key, $course);
            $made++;
        }

        return $made;
    }

    /**
     * Give a course the fields the set lets its instructors set, where it lists none yet, so a course an
     * admin changed keeps its own list and a second load writes nothing.
     *
     * @param  string  $key  The course's key in {@see SampleSetWords::COURSES}.
     * @param  ?Course  $course  The course; null where it is not found.
     */
    private function listEditable(string $key, ?Course $course): void
    {
        $fields = self::EDITABLE_FIELDS[$key] ?? [];
        if ($fields === [] || $course === null || ($this->editable->getListsByCourse([$course->id])[$course->id] ?? []) !== []) {
            return;
        }
        $this->editable->set($course, array_map(static fn (InstructorEditableField $field): array => [new EditableFieldItem($field), null], $fields));
    }

    /**
     * Who can come to a course, whether it asks the waiver and its categories, as the set states them on
     * the rows of its classes: the first row that names it.
     *
     * @param  SampleContext  $context  The load, with its categories.
     * @param  string  $key  The course's key.
     * @return array{audience: EventAudience, agreementsAsked: bool, categoryIds: list<string>}
     */
    private static function rulesOf(SampleContext $context, string $key): array
    {
        foreach (SampleSetWords::EVENTS as $row) {
            if (($row['course'] ?? null) === $key) {
                $category = $context->categories[(string) $row['category']] ?? null;

                return [
                    'audience' => EventAudience::from((string) ($row['audience'] ?? 'everyone')),
                    'agreementsAsked' => ! isset($row['online']),
                    'categoryIds' => $category === null ? [] : [$category->id],
                ];
            }
        }

        return ['audience' => EventAudience::Everyone, 'agreementsAsked' => true, 'categoryIds' => []];
    }

    /**
     * Retire each course the set retires once its last class is over, where it is in use.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        $actions = [];
        foreach (SampleSetWords::COURSES as $key => $course) {
            $details = $context->courses[$key] ?? null;
            if ($course[8] !== true || $details === null || $details->retired) {
                continue;
            }
            $last = null;
            foreach ($context->planned as $row => $events) {
                if ((SampleSetWords::EVENTS[$row]['course'] ?? null) === $key && $events !== []) {
                    $end = $events[count($events) - 1]->end();
                    $last = $last === null || $end > $last ? $end : $last;
                }
            }
            if ($last === null || $last >= $context->now) {
                continue;
            }
            $actions[] = new SampleAction($last->modify('+1 day'), $this->key(), function () use ($details): int {
                $record = $this->courses->record($details->id) ?? throw new \LogicException('A sample course is on record.');
                $this->courses->retire($record);

                return 0;
            });
        }

        return $actions;
    }

    /**
     * An amount in a currency, or none.
     *
     * @param  ?int  $amount  Minor units; null for none.
     * @param  string  $currency  The currency.
     */
    private static function money(?int $amount, string $currency): ?Money
    {
        return $amount === null ? null : new Money($amount, $currency);
    }

    /**
     * The pricing levels of a row: each its name, description, prices, materials fee and number.
     *
     * @param  list<array{0: ?string, 1: ?string, 2: int, 3: ?int, 4: ?int, 5: ?int}>  $levels  The levels.
     * @param  string  $currency  The organization's currency.
     * @return list<PricingLevelInput>
     */
    public static function levelsOf(array $levels, string $currency): array
    {
        return array_map(static fn (array $level): PricingLevelInput => new PricingLevelInput(null, $level[0], $level[1], new Money($level[2], $currency), self::money($level[3], $currency), self::money($level[4], $currency), $level[5]), $levels);
    }

    /**
     * The chapter adds nothing later.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        return 0;
    }
}

<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\SettingsReader;
use App\Enums\Events\AgeLine;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\RecurrenceFrequency;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;
use App\Services\Courses\Courses;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventRepeats;
use App\Services\Events\EventRepository;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Courses\CourseChange;
use App\Support\Events\AreaDetails;
use App\Support\Events\CourseDetails;
use App\Support\Events\EventCategoryDetails;
use App\Support\Events\EventInput;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\MeetingAreaInput;
use App\Support\Events\MeetingInput;
use App\Support\Events\PricingLevelDetails;
use App\Support\Events\PricingLevelInput;
use App\Support\Events\RecurrenceRule;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\System\SystemSettings;

/**
 * Events for tests and samples (docs/codingStandards.md, Tests; section 0.1 of the events plan), built
 * through the events part's services as an operation would build them, never by writing rows. Each type of
 * event the organization runs has a method of its own, under a placeholder name: a weekly open night that
 * nobody registers for, a class for members with few seats and no nonmember's price, a class with two
 * prices and a materials fee, a free public meetup every other week, a members' social, a monthly work
 * day, an online class and a private booking of an area, and {@see todaysMix()} makes all of them.
 *
 * The areas, categories and courses an event names are another part's: the caller makes them and passes
 * their facts. The caller sets who is acting, and the clock.
 */
final readonly class EventFixture
{
    /** The fixture's own names of one level's prices. */
    private const array PRICES = ['prices.member', 'prices.nonmember', 'prices.materialsFee'];

    /**
     * @param  EventRepository  $repository  The events.
     * @param  EventRepeats  $repeats  Their repeats.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  Courses  $courses  A class's course, which is given the categories and the audience the class is made with.
     * @param  CourseInstructors  $courseInstructors  Puts who teaches a class on its course's list of instructors first.
     * @param  EventInstructors  $instructors  Names who teaches a class before it is published.
     * @param  PersonFixture  $people  The person who teaches a class where the caller names nobody.
     */
    public function __construct(
        private EventRepository $repository,
        private EventRepeats $repeats,
        private SettingsReader $settings,
        private Courses $courses,
        private CourseInstructors $courseInstructors,
        private EventInstructors $instructors,
        private PersonFixture $people,
    ) {}

    /**
     * An event made through the part, published unless told otherwise. A class is sent none of its
     * course's details: the categories and the audience it is made with are given to its course, beside what
     * the course names already, as are the seats and the prices it is made with, and the title, the text
     * and the agreement are the course's. A class published is taught first, as publishing asks (EVT-18): by
     * the people given, or by a person made for it where none are, each put on its course's list of
     * instructors. A draft and a general event are given nobody unless people are given.
     *
     * @param  string  $title  What it is called.
     * @param  list<EventCategoryDetails>  $categories  Its categories.
     * @param  EventPlaceInput|AreaPlace|null  $place  Where it is, every meeting held in the areas of an {@see AreaPlace}; null for none.
     * @param  \DateTimeImmutable  $start  Its first meeting's start.
     * @param  array<string, mixed>  $facts  Any other facts, by the names {@see EventInput} takes, with
     *                                       `pricingLevels` as a list of {@see PricingLevelInput}; or one level's
     *                                       `prices.member`, `prices.nonmember` and `prices.materialsFee` as
     *                                       {@see Money}, which the event's first level is given.
     * @param  int  $minutes  How long each meeting lasts.
     * @param  int  $meetings  How many meetings, a week apart.
     * @param  bool  $publish  Whether it is published.
     * @param  ?list<Person>  $instructors  Who teaches it; null or none for a person made for a class published, and nobody for any other.
     *
     * @throws \LogicException When the part refuses it.
     */
    public function event(string $title, array $categories, EventPlaceInput|AreaPlace|null $place, \DateTimeImmutable $start, array $facts = [], int $minutes = 120, int $meetings = 1, bool $publish = true, ?array $instructors = null): Event
    {
        $courseId = is_string($facts['courseId'] ?? null) ? $facts['courseId'] : null;
        $audience = ($facts['audience'] ?? null) instanceof EventAudience ? $facts['audience'] : null;
        $levels = self::levelsOf($facts);
        $sent = ['title', 'categoryIds', ...array_diff(array_keys($facts), self::PRICES), ...($levels === null ? [] : ['pricingLevels'])];
        if ($courseId !== null) {
            $this->courseTakes($courseId, $categories, $audience, is_bool($facts['agreementsAsked'] ?? null) ? $facts['agreementsAsked'] : null, $facts);
            $sent = array_values(array_diff($sent, [...EventInput::COURSE_DETAILS, 'audience']));
        } elseif ($audience !== null) {
            $sent = [...array_values(array_diff($sent, ['audience'])), 'whoCanCome'];
        }
        $input = new EventInput(
            sent: array_values(array_unique($sent)),
            title: $title,
            categoryIds: array_map(static fn (EventCategoryDetails $category): string => $category->id, $categories),
            courseId: is_string($facts['courseId'] ?? null) ? $facts['courseId'] : null,
            audience: $audience,
            ageLines: $audience === null ? null : [],
            private: is_bool($facts['private'] ?? null) ? $facts['private'] : null,
            registration: ($facts['registration'] ?? null) instanceof EventRegistration ? $facts['registration'] : null,
            seats: is_int($facts['seats'] ?? null) ? $facts['seats'] : null,
            pricingLevels: $levels,
            agreementsAsked: is_bool($facts['agreementsAsked'] ?? null) ? $facts['agreementsAsked'] : null,
            description: is_string($facts['description'] ?? null) ? $facts['description'] : null,
        );
        $times = [];
        for ($meeting = 0; $meeting < $meetings; $meeting++) {
            $begins = $start->modify('+'.(7 * $meeting).' days');
            $times[] = new MeetingInput(null, $begins, $begins->modify("+{$minutes} minutes"));
        }
        if ($place instanceof AreaPlace) {
            $times = $place->meetings($times);
        }
        $event = self::made($this->repository->create($input, null, $place instanceof AreaPlace ? $place->place() : $place, $times));
        if ($instructors !== null && $instructors !== []) {
            $this->teach($event, $instructors);
        }

        return $publish ? self::made($this->publish($event)) : $event;
    }

    /**
     * Publish an event as the events part publishes it, a class that nobody teaches being taught first, as
     * publishing a class asks (EVT-18): by the first on its course's list of instructors, or where the list
     * is empty by a person made for it and put on the list. A private event is published as it stands,
     * and refused.
     *
     * @param  Event  $event  The event.
     * @return Event|Refusal What the events part answers.
     *
     * @throws \LogicException When the courses part or the events part refuses who teaches it.
     */
    public function publish(Event $event): Event|Refusal
    {
        if ($event->course_id !== null && $event->private !== true && ($this->instructors->of([$event])[$event->id] ?? []) === []) {
            $this->teach($event, [$this->firstInstructor($event) ?? $this->people->person()]);
        }

        return $this->repository->publish($event);
    }

    /**
     * The first person on the list of instructors of a class's course, by name; null where it is empty.
     *
     * @param  Event  $event  The class.
     *
     * @throws \LogicException When the class names a course not on record.
     */
    private function firstInstructor(Event $event): ?Person
    {
        $facts = $this->courses->getByKeys([(int) $event->course_id])[(int) $event->course_id] ?? throw new \LogicException('The class names a course not on record.');
        $course = $this->courses->record($facts->id) ?? throw new \LogicException('The class names a course not on record.');
        $page = $this->courseInstructors->page($course, new PageRequest(null, 1), static fn (array $people): array => $people);

        return $page instanceof Page ? ($page->items[0] ?? null) : null;
    }

    /**
     * A published class whose instructors have all been taken off since, as a class whose instructor has
     * dropped out (EVT-18): a class is published only with somebody teaching it, and taking them off after
     * is allowed.
     *
     * @param  Event  $event  The class.
     *
     * @throws \LogicException When the events part refuses it.
     */
    public function withoutInstructors(Event $event): Event
    {
        $named = $this->instructors->set($event, []);
        if ($named instanceof Refusal) {
            throw new \LogicException("The sample instructors were refused: {$named->devMessage}");
        }

        return $event;
    }

    /**
     * Name who teaches an event, each put on its course's list of instructors first where it is a class.
     *
     * @param  Event  $event  The event.
     * @param  list<Person>  $people  Who teaches it.
     *
     * @throws \LogicException When the courses part or the events part refuses them.
     */
    private function teach(Event $event, array $people): void
    {
        $facts = $event->course_id === null ? null : ($this->courses->getByKeys([$event->course_id])[$event->course_id] ?? throw new \LogicException('The class names a course not on record.'));
        $course = $facts === null ? null : $this->courses->record($facts->id);
        foreach ($people as $person) {
            $listed = $course === null ? true : $this->courseInstructors->add(null, $course, $person);
            if ($listed instanceof Refusal) {
                throw new \LogicException("The sample instructor was refused: {$listed->devMessage}");
            }
        }
        $named = $this->instructors->set($event, $people);
        if ($named instanceof Refusal) {
            throw new \LogicException("The sample instructors were refused: {$named->devMessage}");
        }
    }

    /**
     * The weekly open night, the open house (survey 1.3): for everyone, nobody registers, free, in its area,
     * repeated weekly.
     *
     * @param  AreaDetails  $area  Its area.
     * @param  EventCategoryDetails  $category  Its category.
     * @param  \DateTimeImmutable  $start  The first night's start.
     * @param  int  $weeks  How many nights, the first among them.
     * @return list<Event> The nights, the first first.
     */
    public function openNights(AreaDetails $area, EventCategoryDetails $category, \DateTimeImmutable $start, int $weeks = 4): array
    {
        $first = $this->event('Open night', [$category], self::area($area), $start, ['registration' => EventRegistration::None, 'description' => 'Come and see the space. Tours are given through the evening.'], 180);

        return [$first, ...$this->repeated($first, RecurrenceFrequency::Weekly, 1, [], $weeks - 1)];
    }

    /**
     * A class for members that gives a sign-off (survey 1.1): its course's seats and member's price, no
     * nonmember's price, the agreement asked.
     *
     * @param  AreaDetails  $area  Its area.
     * @param  EventCategoryDetails  $category  Its category.
     * @param  CourseDetails  $course  Its course.
     * @param  \DateTimeImmutable  $start  Its start.
     */
    public function membersClass(AreaDetails $area, EventCategoryDetails $category, CourseDetails $course, \DateTimeImmutable $start): Event
    {
        return $this->event('Safety class one', [$category], self::area($area), $start, ['courseId' => $course->id, 'audience' => EventAudience::Members]);
    }

    /**
     * A class with two prices and a materials fee (survey 1.2), for everyone.
     *
     * @param  AreaDetails  $area  Its area.
     * @param  EventCategoryDetails  $category  Its category.
     * @param  CourseDetails  $course  Its course, which gives both prices.
     * @param  \DateTimeImmutable  $start  Its start.
     */
    public function twoPriceClass(AreaDetails $area, EventCategoryDetails $category, CourseDetails $course, \DateTimeImmutable $start): Event
    {
        return $this->event('Make and take one', [$category], self::area($area), $start, ['courseId' => $course->id]);
    }

    /**
     * A free public meetup every other week (survey 1.4): for everyone, nobody registers.
     *
     * @param  AreaDetails  $area  Its area.
     * @param  EventCategoryDetails  $category  Its category.
     * @param  \DateTimeImmutable  $start  The first meetup's start.
     * @param  int  $times  How many meetups, the first among them.
     * @return list<Event>
     */
    public function publicMeetups(AreaDetails $area, EventCategoryDetails $category, \DateTimeImmutable $start, int $times = 2): array
    {
        $first = $this->event('Meetup one', [$category], self::area($area), $start, ['registration' => EventRegistration::None]);

        return [$first, ...$this->repeated($first, RecurrenceFrequency::Weekly, 2, [], $times - 1)];
    }

    /**
     * A members' social (survey 1.5): for members, nobody registers.
     *
     * @param  AreaDetails  $area  Its area.
     * @param  EventCategoryDetails  $category  Its category.
     * @param  \DateTimeImmutable  $start  Its start.
     */
    public function membersSocial(AreaDetails $area, EventCategoryDetails $category, \DateTimeImmutable $start): Event
    {
        return $this->event('Members social', [$category], self::area($area), $start, ['audience' => EventAudience::Members, 'registration' => EventRegistration::None]);
    }

    /**
     * The monthly work day (survey 1.6): for members, nobody registers, each month on the same numbered
     * weekday, or on the last such weekday where its first is the last of its month.
     *
     * @param  AreaDetails  $area  Its area.
     * @param  EventCategoryDetails  $category  Its category.
     * @param  \DateTimeImmutable  $start  The first work day's start.
     * @param  int  $months  How many work days, the first among them.
     * @return list<Event>
     */
    public function workDays(AreaDetails $area, EventCategoryDetails $category, \DateTimeImmutable $start, int $months = 2): array
    {
        $first = $this->event('Work day', [$category], self::area($area), $start, ['audience' => EventAudience::Members, 'registration' => EventRegistration::None], 240);

        $local = $start->setTimezone(new \DateTimeZone($this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE)));
        $day = (int) $local->format('j');
        $place = $day + 7 > (int) $local->format('t') ? -1 : intdiv($day - 1, 7) + 1;

        return [$first, ...$this->repeated($first, RecurrenceFrequency::Monthly, 1, [$place.RecurrenceRule::WEEKDAYS[(int) $local->format('N') - 1]], $months - 1)];
    }

    /**
     * An online class (survey 1.2): for everyone, two prices, online at a link.
     *
     * @param  EventCategoryDetails  $category  Its category.
     * @param  CourseDetails  $course  Its course, which gives both prices.
     * @param  \DateTimeImmutable  $start  Its start.
     */
    public function onlineClass(EventCategoryDetails $category, CourseDetails $course, \DateTimeImmutable $start): Event
    {
        return $this->event('Online class one', [$category], new EventPlaceInput(EventPlaceType::Online, onlineLink: 'https://meet.example.org/class-one'), $start, ['courseId' => $course->id]);
    }

    /**
     * A private booking of an area (survey 1.8; decision 25 of the plan): it holds the area and is never
     * published.
     *
     * @param  AreaDetails  $area  The area.
     * @param  EventCategoryDetails  $category  Its category.
     * @param  \DateTimeImmutable  $start  Its start.
     */
    public function privateBooking(AreaDetails $area, EventCategoryDetails $category, \DateTimeImmutable $start): Event
    {
        return $this->event('Private booking', [$category], self::area($area), $start, ['private' => true, 'registration' => EventRegistration::None], 180, publish: false);
    }

    /**
     * Today's mix (section 0.1 of the events plan), from a moment on: an open night every week for four
     * weeks, a class for members, a class with two prices, two public meetups, a members' social, two work
     * days, an online class and a private booking, each at a time of its own so none clashes.
     *
     * @param  AreaDetails  $area  The main area.
     * @param  AreaDetails  $classroom  A second area, for the classes.
     * @param  EventCategoryDetails  $category  The category every event names.
     * @param  CourseDetails  $membersCourse  A course for members, with a member's price alone.
     * @param  CourseDetails  $twoPriceCourse  A course with two prices and a materials fee.
     * @param  \DateTimeImmutable  $from  The first day's midnight in UTC; every event is after it.
     * @return array{openNights: list<Event>, membersClass: Event, twoPriceClass: Event, meetups: list<Event>, membersSocial: Event, workDays: list<Event>, onlineClass: Event, privateBooking: Event}
     */
    public function todaysMix(AreaDetails $area, AreaDetails $classroom, EventCategoryDetails $category, CourseDetails $membersCourse, CourseDetails $twoPriceCourse, \DateTimeImmutable $from): array
    {
        return [
            'openNights' => $this->openNights($area, $category, $from->modify('+1 day 18 hours')),
            'membersClass' => $this->membersClass($classroom, $category, $membersCourse, $from->modify('+2 days 18 hours')),
            'twoPriceClass' => $this->twoPriceClass($classroom, $category, $twoPriceCourse, $from->modify('+3 days 18 hours')),
            'meetups' => $this->publicMeetups($area, $category, $from->modify('+4 days 18 hours')),
            'membersSocial' => $this->membersSocial($area, $category, $from->modify('+5 days 18 hours')),
            'workDays' => $this->workDays($area, $category, $from->modify('+6 days 10 hours')),
            'onlineClass' => $this->onlineClass($category, $twoPriceCourse, $from->modify('+2 days 12 hours')),
            'privateBooking' => $this->privateBooking($area, $category, $from->modify('+3 days 12 hours')),
        ];
    }

    /**
     * A price in the organization's currency.
     *
     * @param  int  $amount  Minor units.
     */
    public function money(int $amount): Money
    {
        return new Money($amount, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY));
    }

    /**
     * A place in areas, each meeting held in them for the whole meeting.
     *
     * @param  AreaDetails  ...$areas  The areas, in order.
     */
    public static function area(AreaDetails ...$areas): AreaPlace
    {
        return new AreaPlace(array_values(array_map(static fn (AreaDetails $area): string => $area->id, $areas)));
    }

    /**
     * A place in areas named by their public ids, each meeting held in them for the whole meeting.
     *
     * @param  string  ...$areaIds  The areas' public ids, in order.
     */
    public static function areaById(string ...$areaIds): AreaPlace
    {
        return new AreaPlace(array_values($areaIds));
    }

    /**
     * The place of an event in areas, which names none of its own: its meetings name them (EVT-25).
     */
    public static function inAreas(): EventPlaceInput
    {
        return new EventPlaceInput(EventPlaceType::Area);
    }

    /**
     * A meeting held in one area for the whole meeting.
     *
     * @param  AreaDetails  $area  The area.
     * @param  ?string  $id  The public id of the meeting it moves; null for a new one.
     * @param  \DateTimeImmutable  $start  Its start.
     * @param  ?\DateTimeImmutable  $end  Its end; null for the start and the event's length.
     */
    public static function meetingIn(AreaDetails $area, ?string $id, \DateTimeImmutable $start, ?\DateTimeImmutable $end): MeetingInput
    {
        return new MeetingInput($id, $start, $end, [new MeetingAreaInput($area->id)]);
    }

    /**
     * Give a class's course the categories, the audience and the agreement a class of it is made with, beside
     * the categories it names already, and the seats and the prices sent for it, which a class reads from
     * its course.
     *
     * @param  string  $courseId  The course.
     * @param  list<EventCategoryDetails>  $categories  The categories.
     * @param  ?EventAudience  $audience  Who it is for; null to leave it.
     * @param  ?bool  $agreementsAsked  Whether its classes ask the agreements of their place; null to leave it.
     * @param  array<string, mixed>  $sent  The facts the class is made with: `seats` and `prices.member` and the like, where given, are the course's from now.
     *
     * @throws \LogicException When the course is not on record, or the change is refused.
     */
    private function courseTakes(string $courseId, array $categories, ?EventAudience $audience, ?bool $agreementsAsked, array $sent): void
    {
        $course = $this->courses->record($courseId) ?? throw new \LogicException('The sample course is not on record.');
        $facts = $this->courses->find($courseId) ?? throw new \LogicException('The sample course is not on record.');
        $wanted = array_values(array_unique([...$facts->categoryKeys, ...array_map(static fn (EventCategoryDetails $category): int => $category->key, $categories)]));
        $levels = self::levelsOf($sent, $facts->pricingLevels[0] ?? null);
        $priced = $levels !== null || array_key_exists('seats', $sent);
        if (! $priced && $wanted === $facts->categoryKeys && ($audience === null || $audience === $facts->whoCanCome->audience) && ($agreementsAsked === null || $agreementsAsked === $facts->agreementsAsked)) {
            return;
        }
        $ids = array_map(static fn (EventCategoryDetails $category): string => $category->id, $categories);
        $known = $this->courses->categoryIdsOf($course);
        $changed = $this->courses->change($course, new CourseChange(null, null,
            $levels,
            false, null,
            array_key_exists('seats', $sent), is_int($sent['seats'] ?? null) ? $sent['seats'] : null,
            $audience === null ? null : $this->linesOf($facts), $audience, $agreementsAsked, array_values(array_unique([...$known, ...$ids]))));
        if ($changed instanceof Refusal) {
            throw new \LogicException("The sample course was refused: {$changed->devMessage}");
        }
    }

    /**
     * The pricing levels a fixture's facts give: `pricingLevels` whole, or one level of the prices given,
     * each price not given kept from the level it changes; null where neither is given.
     *
     * @param  array<string, mixed>  $facts  The facts.
     * @param  ?PricingLevelDetails  $first  The first level of the record the prices change, kept by its id; null for a new one.
     * @return ?list<PricingLevelInput>
     */
    private static function levelsOf(array $facts, ?PricingLevelDetails $first = null): ?array
    {
        if (is_array($facts['pricingLevels'] ?? null)) {
            return array_values(array_filter($facts['pricingLevels'], static fn (mixed $level): bool => $level instanceof PricingLevelInput));
        }
        if (array_intersect(self::PRICES, array_keys($facts)) === []) {
            return null;
        }
        $money = static fn (string $field, ?Money $kept): ?Money => array_key_exists($field, $facts) ? (($facts[$field] ?? null) instanceof Money ? $facts[$field] : null) : $kept;

        return [new PricingLevelInput($first?->id, $first?->name, $first?->description, $money('prices.member', $first?->memberPrice), $money('prices.nonmember', $first?->nonmemberPrice), $money('prices.materialsFee', $first?->materialsFee), $first?->limit)];
    }

    /**
     * A course's age lines as a change sends them.
     *
     * @param  CourseDetails  $course  The course.
     * @return list<array{fromAge: int, line: AgeLine}>
     */
    private function linesOf(CourseDetails $course): array
    {
        $lines = [];
        foreach ($course->whoCanCome->ageLines->all() as $fromAge => $line) {
            $lines[] = ['fromAge' => $fromAge, 'line' => $line];
        }

        return $lines;
    }

    /**
     * Repeats of an event, none where none are asked.
     *
     * @param  Event  $event  The event.
     * @param  RecurrenceFrequency  $frequency  How often: weekly on the event's weekday, or monthly on a numbered weekday.
     * @param  int  $interval  Every so many of them.
     * @param  list<string>  $byDay  The numbered weekday of a monthly one; empty for a weekly one.
     * @param  int  $times  How many repeats, the event not counted.
     * @return list<Event>
     *
     * @throws \LogicException When the part refuses them.
     */
    private function repeated(Event $event, RecurrenceFrequency $frequency, int $interval, array $byDay, int $times): array
    {
        if ($times < 1) {
            return [];
        }
        $made = $this->repeats->repeat($event, $frequency, $interval, $byDay, [], $times + 1, null);
        if ($made instanceof Refusal) {
            throw new \LogicException("The sample repeats were refused: {$made->devMessage}");
        }

        return $made;
    }

    /**
     * What the part made; fails for a refusal.
     *
     * @param  Event|Refusal  $made  The answer.
     *
     * @throws \LogicException When it is a refusal.
     */
    private static function made(Event|Refusal $made): Event
    {
        if ($made instanceof Refusal) {
            throw new \LogicException("The sample event was refused: {$made->devMessage}");
        }

        return $made;
    }
}

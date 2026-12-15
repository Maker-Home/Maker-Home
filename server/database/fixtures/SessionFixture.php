<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\SettingsReader;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\RecurrenceFrequency;
use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionRegistration;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\Programs;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepeats;
use App\Services\Sessions\SessionRepository;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Memberships\Money;
use App\Support\Programs\NewProgram;
use App\Support\Programs\ProgramChange;
use App\Support\Refusal;
use App\Support\Sessions\AreaDetails;
use App\Support\Sessions\BookedAreaInput;
use App\Support\Sessions\CategoryDetails;
use App\Support\Sessions\PricingLevelDetails;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\ProgramDetails;
use App\Support\Sessions\RecurrenceRule;
use App\Support\Sessions\SessionInput;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\Sessions\SessionTimesInput;
use App\Support\System\SystemSettings;

/**
 * Sessions for tests and samples (docs/codingStandards.md, Tests; section 0.1 of the sessions plan), built
 * through the events part's services as an operation would build them, never by writing rows. Each type of
 * event the organization runs has a method of its own, under a placeholder name: a weekly open night that
 * nobody registers for, a class for members with few seats and no nonmember's price, a class with two
 * prices and a materials fee, a free public meetup every other week, a members' social, a monthly work
 * day, an online class and a private booking of an area, and {@see todaysMix()} makes all of them.
 *
 * The areas, categories and programs a session names are another part's: the caller makes them and passes
 * their facts. The caller sets who is acting, and the clock.
 */
final readonly class SessionFixture
{
    /** The fixture's own names of one level's prices. */
    private const array PRICES = ['prices.member', 'prices.nonmember', 'prices.materialsFee'];

    /**
     * @param  SessionRepository  $repository  The sessions.
     * @param  SessionRepeats  $repeats  Their repeats.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  Programs  $programs  A class's program, which is given the categories and the audience the class is made with.
     * @param  ProgramInstructors  $programInstructors  Puts who teaches a class on its program's list of instructors first.
     * @param  SessionInstructors  $instructors  Names who teaches a class before it is published.
     * @param  PersonFixture  $people  The person who teaches a class where the caller names nobody.
     */
    public function __construct(
        private SessionRepository $repository,
        private SessionRepeats $repeats,
        private SettingsReader $settings,
        private Programs $programs,
        private ProgramInstructors $programInstructors,
        private SessionInstructors $instructors,
        private PersonFixture $people,
    ) {}

    /**
     * A session made through the part, published unless told otherwise. Where no program is named, a program
     * of type event is made for it first, named by its title and given its categories, who it is for, its
     * text, its seats, its prices and whether agreements are asked. Where a program is named, the categories
     * and the audience it is made with are given to the program, beside what the program names already, as
     * are the seats and the prices it is made with. A session of a class published is taught first, as
     * publishing asks (EVT-18): by the people given, or by a person made for it where none are, each put on
     * its program's list of instructors. A draft and a session of an event are given nobody unless people are
     * given.
     *
     * @param  string  $title  What its program is called, where one is made for it.
     * @param  list<CategoryDetails>  $categories  Its categories.
     * @param  SessionPlaceInput|AreaPlace|null  $place  Where it is, held in the areas of an {@see AreaPlace} for the whole session; null for none.
     * @param  \DateTimeImmutable  $start  Its start.
     * @param  array<string, mixed>  $facts  Its own `private` and `guestLimit`, and for its
     *                                       program `programId`, `audience`, `registration`, `seats`, `description`,
     *                                       `agreementsAsked`, `pricingLevels` as a list of
     *                                       {@see PricingLevelInput}, or one level's `prices.member`,
     *                                       `prices.nonmember` and `prices.materialsFee` as {@see Money}.
     * @param  int  $minutes  How long it lasts.
     * @param  bool  $publish  Whether it is published.
     * @param  ?list<Person>  $instructors  Who teaches it; null or none for a person made for a class published, and nobody for any other.
     *
     * @throws \LogicException When the part refuses it.
     */
    public function event(string $title, array $categories, SessionPlaceInput|AreaPlace|null $place, \DateTimeImmutable $start, array $facts = [], int $minutes = 120, bool $publish = true, ?array $instructors = null): Session
    {
        $programId = is_string($facts['programId'] ?? null) ? $facts['programId'] : null;
        $audience = ($facts['audience'] ?? null) instanceof ProgramAudience ? $facts['audience'] : null;
        if ($programId !== null) {
            $this->programTakes($programId, $categories, $audience, $facts);
        } else {
            $programId = $this->eventProgram($title, $categories, $audience, $facts)->public_id;
        }
        $program = $this->programs->find($programId) ?? throw new \LogicException('The sample program is not on record.');
        $own = array_values(array_intersect(array_keys($facts), ['private', 'guestLimit']));
        $input = new SessionInput(
            sent: $own,
            private: is_bool($facts['private'] ?? null) ? $facts['private'] : null,
            guestLimit: is_int($facts['guestLimit'] ?? null) ? $facts['guestLimit'] : null,
        );
        $times = new SessionTimesInput($start, $start->modify("+{$minutes} minutes"), $place instanceof AreaPlace ? $place->areaInputs() : []);
        $session = self::made($this->repository->create($program, $input, null, $place instanceof AreaPlace ? $place->place() : $place, $times));
        if ($instructors !== null && $instructors !== []) {
            $this->teach($session, $instructors);
        }

        return $publish ? self::made($this->publish($session)) : $session;
    }

    /**
     * A program of type event, as one is made for a session that names none, from its facts.
     *
     * @param  string  $title  Its name.
     * @param  list<CategoryDetails>  $categories  Its categories.
     * @param  ?ProgramAudience  $audience  Who it is for; null for everyone.
     * @param  array<string, mixed>  $facts  Its facts, as {@see event()} takes them.
     *
     * @throws \LogicException When the programs part refuses it.
     */
    public function eventProgram(string $title, array $categories = [], ?ProgramAudience $audience = null, array $facts = []): Program
    {
        $made = $this->programs->create(new NewProgram(
            name: $title,
            description: is_string($facts['description'] ?? null) ? $facts['description'] : '',
            pricingLevels: self::levelsOf($facts) ?? [PricingLevelInput::blank()],
            lengthSeconds: null,
            seats: is_int($facts['seats'] ?? null) ? $facts['seats'] : null,
            ageLines: [],
            type: ProgramType::EventProgram,
            audience: $audience ?? ProgramAudience::Everyone,
            categoryIds: array_map(static fn (CategoryDetails $category): string => $category->id, $categories),
            agreementsAsked: is_bool($facts['agreementsAsked'] ?? null) ? $facts['agreementsAsked'] : true,
            registration: ($facts['registration'] ?? null) instanceof SessionRegistration ? $facts['registration'] : SessionRegistration::Here,
        ));
        if ($made instanceof Refusal) {
            throw new \LogicException("The sample program was refused: {$made->devMessage}");
        }

        return $made;
    }

    /**
     * Publish an event as the events part publishes it, a class that nobody teaches being taught first, as
     * publishing a class asks (EVT-18): by the first on its program's list of instructors, or where the list
     * is empty by a person made for it and put on the list. A private session is published as it stands,
     * and refused.
     *
     * @param  Session  $session  The session.
     * @return Session|Refusal What the events part answers.
     *
     * @throws \LogicException When the programs part or the events part refuses who teaches it.
     */
    public function publish(Session $session): Session|Refusal
    {
        if (($this->programs->getByKeys([$session->program_id])[$session->program_id] ?? null)?->isClass() === true && $session->private !== true && ($this->instructors->of([$session])[$session->id] ?? []) === []) {
            $this->teach($session, [$this->firstInstructor($session) ?? $this->people->person()]);
        }

        return $this->repository->publish($session);
    }

    /**
     * The first person on the list of instructors of a class's program, by name; null where it is empty.
     *
     * @param  Session  $session  The class.
     *
     * @throws \LogicException When the class names a program not on record.
     */
    private function firstInstructor(Session $session): ?Person
    {
        $facts = $this->programs->getByKeys([(int) $session->program_id])[(int) $session->program_id] ?? throw new \LogicException('The class names a program not on record.');
        $program = $this->programs->record($facts->id) ?? throw new \LogicException('The class names a program not on record.');
        $page = $this->programInstructors->page($program, new PageRequest(null, 1), static fn (array $people): array => $people);

        return $page instanceof Page ? ($page->items[0] ?? null) : null;
    }

    /**
     * A published session whose instructors have all been taken off since, as a class whose instructor has
     * dropped out (EVT-18): a session is published only with somebody teaching it, and taking them off after
     * is allowed.
     *
     * @param  Session  $session  The class.
     *
     * @throws \LogicException When the events part refuses it.
     */
    public function withoutInstructors(Session $session): Session
    {
        $named = $this->instructors->set($session, []);
        if ($named instanceof Refusal) {
            throw new \LogicException("The sample instructors were refused: {$named->devMessage}");
        }

        return $session;
    }

    /**
     * Name who teaches an event, each put on its program's list of instructors first where it is a class.
     *
     * @param  Session  $session  The session.
     * @param  list<Person>  $people  Who teaches it.
     *
     * @throws \LogicException When the programs part or the events part refuses them.
     */
    private function teach(Session $session, array $people): void
    {
        $facts = $this->programs->getByKeys([$session->program_id])[$session->program_id] ?? throw new \LogicException('The session names a program not on record.');
        $program = $facts->isClass() ? $this->programs->record($facts->id) : null;
        foreach ($people as $person) {
            $listed = $program === null ? true : $this->programInstructors->add(null, $program, $person);
            if ($listed instanceof Refusal) {
                throw new \LogicException("The sample instructor was refused: {$listed->devMessage}");
            }
        }
        $named = $this->instructors->set($session, $people);
        if ($named instanceof Refusal) {
            throw new \LogicException("The sample instructors were refused: {$named->devMessage}");
        }
    }

    /**
     * The weekly open night, the open house (survey 1.3): for everyone, nobody registers, free, in its area,
     * repeated weekly.
     *
     * @param  AreaDetails  $area  Its area.
     * @param  CategoryDetails  $category  Its category.
     * @param  \DateTimeImmutable  $start  The first night's start.
     * @param  int  $weeks  How many nights, the first among them.
     * @return list<Session> The nights, the first first.
     */
    public function openNights(AreaDetails $area, CategoryDetails $category, \DateTimeImmutable $start, int $weeks = 4): array
    {
        $first = $this->event('Open night', [$category], self::area($area), $start, ['registration' => SessionRegistration::None, 'description' => 'Come and see the space. Tours are given through the evening.'], 180);

        return [$first, ...$this->repeated($first, RecurrenceFrequency::Weekly, 1, [], $weeks - 1)];
    }

    /**
     * A class for members that gives a sign-off (survey 1.1): its program's seats and member's price, no
     * nonmember's price, the agreement asked.
     *
     * @param  AreaDetails  $area  Its area.
     * @param  CategoryDetails  $category  Its category.
     * @param  ProgramDetails  $program  Its program.
     * @param  \DateTimeImmutable  $start  Its start.
     */
    public function membersClass(AreaDetails $area, CategoryDetails $category, ProgramDetails $program, \DateTimeImmutable $start): Session
    {
        return $this->event('Safety class one', [$category], self::area($area), $start, ['programId' => $program->id, 'audience' => ProgramAudience::Members]);
    }

    /**
     * A class with two prices and a materials fee (survey 1.2), for everyone.
     *
     * @param  AreaDetails  $area  Its area.
     * @param  CategoryDetails  $category  Its category.
     * @param  ProgramDetails  $program  Its program, which gives both prices.
     * @param  \DateTimeImmutable  $start  Its start.
     */
    public function twoPriceClass(AreaDetails $area, CategoryDetails $category, ProgramDetails $program, \DateTimeImmutable $start): Session
    {
        return $this->event('Make and take one', [$category], self::area($area), $start, ['programId' => $program->id]);
    }

    /**
     * A free public meetup every other week (survey 1.4): for everyone, nobody registers.
     *
     * @param  AreaDetails  $area  Its area.
     * @param  CategoryDetails  $category  Its category.
     * @param  \DateTimeImmutable  $start  The first meetup's start.
     * @param  int  $times  How many meetups, the first among them.
     * @return list<Session>
     */
    public function publicMeetups(AreaDetails $area, CategoryDetails $category, \DateTimeImmutable $start, int $times = 2): array
    {
        $first = $this->event('Meetup one', [$category], self::area($area), $start, ['registration' => SessionRegistration::None]);

        return [$first, ...$this->repeated($first, RecurrenceFrequency::Weekly, 2, [], $times - 1)];
    }

    /**
     * A members' social (survey 1.5): for members, nobody registers.
     *
     * @param  AreaDetails  $area  Its area.
     * @param  CategoryDetails  $category  Its category.
     * @param  \DateTimeImmutable  $start  Its start.
     */
    public function membersSocial(AreaDetails $area, CategoryDetails $category, \DateTimeImmutable $start): Session
    {
        return $this->event('Members social', [$category], self::area($area), $start, ['audience' => ProgramAudience::Members, 'registration' => SessionRegistration::None]);
    }

    /**
     * The monthly work day (survey 1.6): for members, nobody registers, each month on the same numbered
     * weekday, or on the last such weekday where its first is the last of its month.
     *
     * @param  AreaDetails  $area  Its area.
     * @param  CategoryDetails  $category  Its category.
     * @param  \DateTimeImmutable  $start  The first work day's start.
     * @param  int  $months  How many work days, the first among them.
     * @return list<Session>
     */
    public function workDays(AreaDetails $area, CategoryDetails $category, \DateTimeImmutable $start, int $months = 2): array
    {
        $first = $this->event('Work day', [$category], self::area($area), $start, ['audience' => ProgramAudience::Members, 'registration' => SessionRegistration::None], 240);

        $local = $start->setTimezone(new \DateTimeZone($this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE)));
        $day = (int) $local->format('j');
        $place = $day + 7 > (int) $local->format('t') ? -1 : intdiv($day - 1, 7) + 1;

        return [$first, ...$this->repeated($first, RecurrenceFrequency::Monthly, 1, [$place.RecurrenceRule::WEEKDAYS[(int) $local->format('N') - 1]], $months - 1)];
    }

    /**
     * An online class (survey 1.2): for everyone, two prices, online at a link.
     *
     * @param  CategoryDetails  $category  Its category.
     * @param  ProgramDetails  $program  Its program, which gives both prices.
     * @param  \DateTimeImmutable  $start  Its start.
     */
    public function onlineClass(CategoryDetails $category, ProgramDetails $program, \DateTimeImmutable $start): Session
    {
        return $this->event('Online class one', [$category], new SessionPlaceInput(SessionPlaceType::Online, onlineLink: 'https://meet.example.org/class-one'), $start, ['programId' => $program->id]);
    }

    /**
     * A private booking of an area (survey 1.8; decision 25 of the plan): it holds the area and is never
     * published.
     *
     * @param  AreaDetails  $area  The area.
     * @param  CategoryDetails  $category  Its category.
     * @param  \DateTimeImmutable  $start  Its start.
     */
    public function privateBooking(AreaDetails $area, CategoryDetails $category, \DateTimeImmutable $start): Session
    {
        return $this->event('Private booking', [$category], self::area($area), $start, ['private' => true, 'registration' => SessionRegistration::None], 180, publish: false);
    }

    /**
     * Today's mix (section 0.1 of the events plan), from a moment on: an open night every week for four
     * weeks, a class for members, a class with two prices, two public meetups, a members' social, two work
     * days, an online class and a private booking, each at a time of its own so none clashes.
     *
     * @param  AreaDetails  $area  The main area.
     * @param  AreaDetails  $classroom  A second area, for the classes.
     * @param  CategoryDetails  $category  The category every session names.
     * @param  ProgramDetails  $membersProgram  A program for members, with a member's price alone.
     * @param  ProgramDetails  $twoPriceProgram  A program with two prices and a materials fee.
     * @param  \DateTimeImmutable  $from  The first day's midnight in UTC; every session is after it.
     * @return array{openNights: list<Session>, membersClass: Session, twoPriceClass: Session, meetups: list<Session>, membersSocial: Session, workDays: list<Session>, onlineClass: Session, privateBooking: Session}
     */
    public function todaysMix(AreaDetails $area, AreaDetails $classroom, CategoryDetails $category, ProgramDetails $membersProgram, ProgramDetails $twoPriceProgram, \DateTimeImmutable $from): array
    {
        return [
            'openNights' => $this->openNights($area, $category, $from->modify('+1 day 18 hours')),
            'membersClass' => $this->membersClass($classroom, $category, $membersProgram, $from->modify('+2 days 18 hours')),
            'twoPriceClass' => $this->twoPriceClass($classroom, $category, $twoPriceProgram, $from->modify('+3 days 18 hours')),
            'meetups' => $this->publicMeetups($area, $category, $from->modify('+4 days 18 hours')),
            'membersSocial' => $this->membersSocial($area, $category, $from->modify('+5 days 18 hours')),
            'workDays' => $this->workDays($area, $category, $from->modify('+6 days 10 hours')),
            'onlineClass' => $this->onlineClass($category, $twoPriceProgram, $from->modify('+2 days 12 hours')),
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
     * A place in areas, each held for the whole session.
     *
     * @param  AreaDetails  ...$areas  The areas, in order.
     */
    public static function area(AreaDetails ...$areas): AreaPlace
    {
        return new AreaPlace(array_values(array_map(static fn (AreaDetails $area): string => $area->id, $areas)));
    }

    /**
     * A place in areas named by their public ids, each held for the whole session.
     *
     * @param  string  ...$areaIds  The areas' public ids, in order.
     */
    public static function areaById(string ...$areaIds): AreaPlace
    {
        return new AreaPlace(array_values($areaIds));
    }

    /**
     * The place of a session in areas, which names none of its own: the session books them (EVT-25).
     */
    public static function inAreas(): SessionPlaceInput
    {
        return new SessionPlaceInput(SessionPlaceType::Area);
    }

    /**
     * A session's times in one area, held for the whole session.
     *
     * @param  AreaDetails  $area  The area.
     * @param  \DateTimeImmutable  $start  Its start.
     * @param  ?\DateTimeImmutable  $end  Its end; null for the start and the length it takes.
     */
    public static function timesIn(AreaDetails $area, \DateTimeImmutable $start, ?\DateTimeImmutable $end): SessionTimesInput
    {
        return new SessionTimesInput($start, $end, [new BookedAreaInput($area->id)]);
    }

    /**
     * Give a class's program the categories and the audience a session of it is made with, beside
     * the categories it names already, and the seats and the prices sent for it, which a class reads from
     * its program.
     *
     * @param  string  $programId  The program.
     * @param  list<CategoryDetails>  $categories  The categories.
     * @param  ?ProgramAudience  $audience  Who it is for; null to leave it.
     * @param  array<string, mixed>  $sent  The facts the class is made with: `seats` and `prices.member` and the like, where given, are the program's from now.
     *
     * @throws \LogicException When the program is not on record, or the change is refused.
     */
    private function programTakes(string $programId, array $categories, ?ProgramAudience $audience, array $sent): void
    {
        $program = $this->programs->record($programId) ?? throw new \LogicException('The sample program is not on record.');
        $facts = $this->programs->find($programId) ?? throw new \LogicException('The sample program is not on record.');
        $wanted = array_values(array_unique([...$facts->categoryKeys, ...array_map(static fn (CategoryDetails $category): int => $category->key, $categories)]));
        $levels = self::levelsOf($sent, $facts->pricingLevels[0] ?? null);
        $priced = $levels !== null || array_key_exists('seats', $sent);
        $registration = ($sent['registration'] ?? null) instanceof SessionRegistration && $sent['registration'] !== $facts->registration ? $sent['registration'] : null;
        if (! $priced && $registration === null && $wanted === $facts->categoryKeys && ($audience === null || $audience === $facts->whoCanCome->audience)) {
            return;
        }
        $ids = array_map(static fn (CategoryDetails $category): string => $category->id, $categories);
        $known = $this->programs->categoryIdsOf($program);
        $changed = $this->programs->change($program, new ProgramChange(null, null,
            $levels,
            false, null,
            array_key_exists('seats', $sent), is_int($sent['seats'] ?? null) ? $sent['seats'] : null,
            $audience === null ? null : $this->linesOf($facts), $audience, array_values(array_unique([...$known, ...$ids])), registration: $registration));
        if ($changed instanceof Refusal) {
            throw new \LogicException("The sample program was refused: {$changed->devMessage}");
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
     * A program's age lines as a change sends them.
     *
     * @param  ProgramDetails  $program  The program.
     * @return list<array{fromAge: int, line: AgeLine}>
     */
    private function linesOf(ProgramDetails $program): array
    {
        $lines = [];
        foreach ($program->whoCanCome->ageLines->all() as $fromAge => $line) {
            $lines[] = ['fromAge' => $fromAge, 'line' => $line];
        }

        return $lines;
    }

    /**
     * Repeats of a session, none where none are asked.
     *
     * @param  Session  $session  The session.
     * @param  RecurrenceFrequency  $frequency  How often: weekly on the session's weekday, or monthly on a numbered weekday.
     * @param  int  $interval  Every so many of them.
     * @param  list<string>  $byDay  The numbered weekday of a monthly one; empty for a weekly one.
     * @param  int  $times  How many repeats, the session not counted.
     * @return list<Session>
     *
     * @throws \LogicException When the part refuses them.
     */
    private function repeated(Session $session, RecurrenceFrequency $frequency, int $interval, array $byDay, int $times): array
    {
        if ($times < 1) {
            return [];
        }
        $made = $this->repeats->repeat($session, $frequency, $interval, $byDay, [], $times + 1, null);
        if ($made instanceof Refusal) {
            throw new \LogicException("The sample repeats were refused: {$made->devMessage}");
        }

        return $made;
    }

    /**
     * What the part made; fails for a refusal.
     *
     * @param  Session|Refusal  $made  The answer.
     *
     * @throws \LogicException When it is a refusal.
     */
    private static function made(Session|Refusal $made): Session
    {
        if ($made instanceof Refusal) {
            throw new \LogicException("The sample event was refused: {$made->devMessage}");
        }

        return $made;
    }
}

<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Enums\Events\EventAudience;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\RegistrationState;
use App\Enums\NoShows\RegistrationBlockState;
use App\Models\Events\Event;
use App\Models\Events\EventInstructor;
use App\Models\NoShows\NoShowAppeal;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Events\EventRepository;
use App\Services\NoShows\NoShowAcknowledgments;
use App\Services\NoShows\NoShowAppeals;
use App\Services\NoShows\NoShowExcuses;
use App\Services\NoShows\NoShowLadder;
use App\Services\NoShows\RegistrationBlockDecisions;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\Registrations;
use App\Support\ActedBy;
use App\Support\NoShows\NoShow;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationAsk;

/**
 * The sample no-shows (docs/design.md EVT-21): six sample people, each named by what their no-shows are
 * to show, miss past classes. Through the walk, three days before each past class open to everyone,
 * the oldest first, the sample admin registers at no charge each of the six who has not yet missed as
 * many classes as they are to, after the registrations chapter has filled the class. At the real now,
 * after the attendance chapter has taken its class, each class one of them was so registered for has
 * everyone else confirmed checked in at its first meeting and its attendance submitted by the sample
 * admin, so the six are its no-shows, each only while they have missed fewer than they are to, a class
 * the attendance chapter took counted already; and each of the six is settled on the ladder: one counted no-show
 * gives a warning, and two give a block that waits for an admin. Then the sample admin decides: the
 * block of `blocked` is approved, that of `declined` declined, and the latest no-show of `excused` is
 * excused, which withdraws its block; and the person whose warning is to show as acknowledged
 * acknowledges it themselves. Then `waiting` appeals the no-show their waiting block is for, and the
 * appeal waits; and `blocked` appeals theirs, which the sample admin declines. A class the attendance chapter's teacher
 * teaches, or whose attendance is submitted already, is left as it is. A person registered so once is
 * registered no more, a class submitted is taken no more, a block decided waits no more and a person
 * with a no-show excused is excused no more, and a no-show appealed, or whose appeals closed, is appealed
 * no more, so a second load, or a load weeks on, adds nothing.
 */
final readonly class NoShowSamples implements SampleChapter
{
    /**
     * The six sample people, by roster number, by what their no-shows show: a warning not acknowledged
     * and one acknowledged, one counted no-show each; and a block that waits, one approved, one declined
     * and one whose no-show is excused, two counted no-shows each, so each has a block that waits until the
     * sample admin decides it.
     */
    public const array PEOPLE = ['warning' => 114, 'acknowledged' => 144, 'waiting' => 67, 'blocked' => 2, 'declined' => 4, 'excused' => 104];

    /** How many classes each of them misses, by what they show. */
    private const array MISSED = ['warning' => 1, 'acknowledged' => 1, 'waiting' => 2, 'blocked' => 2, 'declined' => 2, 'excused' => 2];

    /** How long before a past class they register for it, as the registrations chapter's people do. */
    private const string REGISTERED_AHEAD = '-3 days';

    /** The roster number of the sample member who teaches the attendance chapter's class. */
    private const int TEACHER = 0;

    /** Why the sample admin declines the block of `declined`. */
    private const string DECLINE_REASON = 'Called ahead both times; the messages did not reach the instructor.';

    /** Why `waiting` and `blocked` appeal. */
    private const string APPEAL_REASON = 'My bus broke down on the way, and I called ahead to say so.';

    /** Why the sample admin declines the appeal of `blocked`. */
    private const string APPEAL_DECLINE_REASON = 'The front desk has no call on record for that day.';

    /** Why the sample admin excuses the latest no-show of `excused`. */
    private const string EXCUSE_REASON = 'Was in hospital that week.';

    /**
     * @param  Registrations  $registrations  Registers each of them.
     * @param  EventRepository  $repository  Each class's meetings.
     * @param  CheckIns  $checkIns  Checks everyone else in.
     * @param  AttendanceSubmissions  $submissions  Submits each class's attendance.
     * @param  NoShowLadder  $ladder  Settles each of them.
     * @param  RegistrationBlockDecisions  $decisions  Approves and declines a block.
     * @param  NoShowExcuses  $excuses  Excuses a no-show.
     * @param  NoShowAcknowledgments  $acknowledgments  Acknowledges the warning of the one whose warning is acknowledged.
     * @param  NoShowAppeals  $appeals  Makes two appeals, and declines one.
     */
    public function __construct(
        private Registrations $registrations,
        private EventRepository $repository,
        private CheckIns $checkIns,
        private AttendanceSubmissions $submissions,
        private NoShowLadder $ladder,
        private RegistrationBlockDecisions $decisions,
        private NoShowExcuses $excuses,
        private NoShowAcknowledgments $acknowledgments,
        private NoShowAppeals $appeals,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'noShows';
    }

    /**
     * What the chapter holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'no-shows at past classes, with a warning, blocks that wait, one approved, one declined, a no-show excused, and appeals, one waiting and one declined';
    }

    /**
     * Nothing is made at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Three days before each past class open to everyone, the oldest first, register each of the six who
     * has not missed as many classes as they are to.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        $classes = [];
        foreach ($context->planned as $row => $events) {
            $details = SampleSetWords::EVENTS[$row];
            if (($details['registration'] ?? 'none') !== EventRegistration::Here->value || ! is_string($details['course'] ?? null) || ($details['audience'] ?? EventAudience::Everyone->value) !== EventAudience::Everyone->value) {
                continue;
            }
            foreach ($events as $event) {
                $state = EventPlan::stateOf($details, $event->step);
                $at = $event->start()->modify(self::REGISTERED_AHEAD);
                if ($event->end() >= $context->now || $at < $context->walkStart || ($state !== null && in_array($state[0], ['canceled', 'draft'], true))) {
                    continue;
                }
                $classes[$row.':'.$event->step] = $at;
            }
        }
        asort($classes);
        $actions = [];
        foreach ($classes as $key => $at) {
            $actions[] = new SampleAction($at, $this->key(), fn (): int => $this->register($context, $key));
        }

        return $actions;
    }

    /**
     * Take the attendance of each class one of the six was registered for here, and settle each of them.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $people = self::people($context);
        if ($people === []) {
            return 0;
        }
        $keys = array_map(static fn (Person $person): int => $person->id, $people);
        $reason = SampleSetWords::REASONS['registeredByPhone'];
        $teacher = $context->people[self::TEACHER] ?? null;
        $classes = (new Event)->newQuery()->whereNull('attendance_submitted_at')->whereNull('canceled_at')
            ->whereIn('id', (new Registration)->newQuery()->whereIn('person_id', $keys)->where('reason', $reason)->whereNull('canceled_at')->select('event_id'))
            ->orderBy('id')->get()->all();
        $missed = [];
        foreach ($this->ladder->getByPerson($people) as $personKey => $ladder) {
            $missed[$personKey] = count(array_filter($ladder, static fn (NoShow $noShow): bool => $noShow->counts));
        }
        $wanted = [];
        foreach (self::PEOPLE as $purpose => $number) {
            if (isset($context->people[$number])) {
                $wanted[$context->people[$number]->id] = self::MISSED[$purpose];
            }
        }
        $made = 0;
        foreach ($classes as $class) {
            $meetings = $this->repository->meetingsOf([$class])[$class->id] ?? [];
            $taught = $teacher !== null && (new EventInstructor)->newQuery()->where('event_id', $class->id)->where('person_id', $teacher->id)->exists();
            if ($meetings === [] || $taught || ! $this->repository->isOver($meetings)) {
                continue;
            }
            foreach ((new Registration)->newQuery()->where('event_id', $class->id)->orderBy('id')->get()->all() as $registration) {
                if ($registration->state() !== RegistrationState::Confirmed) {
                    continue;
                }
                // One of the six registered here misses it while they have missed fewer classes than they
                // are to, another class of the set's having been counted already.
                if ($registration->reason === $reason && ($missed[$registration->person_id] ?? PHP_INT_MAX) < ($wanted[$registration->person_id] ?? 0)) {
                    $missed[$registration->person_id]++;

                    continue;
                }
                $done = $this->checkIns->checkIn($class, $registration, $meetings[0], false, true, ActedBy::system());
                if ($done instanceof Refusal) {
                    throw new \LogicException('A sample check-in was refused: '.$done->devMessage);
                }
                $made++;
            }
            $submitted = $this->submissions->submit($class, ActedBy::person($context->admin()));
            if ($submitted instanceof Refusal) {
                throw new \LogicException('A sample class refused its attendance: '.$submitted->devMessage);
            }
            $made++;
        }
        $blocks = (new RegistrationBlock)->newQuery()->whereIn('person_id', $keys)->count();
        foreach ($people as $person) {
            $this->ladder->settle($person);
        }
        $made += $this->decide($context);
        $made += $this->acknowledged($context);
        $made += $this->appealed($context);

        return $made + (new RegistrationBlock)->newQuery()->whereIn('person_id', $keys)->count() - $blocks;
    }

    /**
     * As the sample admin, approve the waiting block of `blocked`, decline that of `declined`, and excuse
     * the latest counted no-show of `excused` where none of theirs is excused yet.
     *
     * @param  SampleContext  $context  The load.
     * @return int How many decisions were made.
     */
    private function decide(SampleContext $context): int
    {
        $made = 0;
        $waiting = static fn (Person $person): ?RegistrationBlock => (new RegistrationBlock)->newQuery()->where('person_id', $person->id)->where('state', RegistrationBlockState::Pending->value)->first();
        $blocked = $context->people[self::PEOPLE['blocked']] ?? null;
        $block = $blocked === null ? null : $waiting($blocked);
        if ($block !== null) {
            $approved = $this->decisions->approve($block, ActedBy::person($context->admin()));
            if ($approved instanceof Refusal) {
                throw new \LogicException('A sample block was not approved: '.$approved->devMessage);
            }
            $made++;
        }
        $declined = $context->people[self::PEOPLE['declined']] ?? null;
        $block = $declined === null ? null : $waiting($declined);
        if ($block !== null) {
            $done = $this->decisions->decline($block, ActedBy::person($context->admin()), self::DECLINE_REASON);
            if ($done instanceof Refusal) {
                throw new \LogicException('A sample block was not declined: '.$done->devMessage);
            }
            $made++;
        }
        $excused = $context->people[self::PEOPLE['excused']] ?? null;
        $ladder = $excused === null ? [] : $this->ladder->getByPerson([$excused])[$excused->id];
        $counted = array_values(array_filter($ladder, static fn (NoShow $noShow): bool => $noShow->counts));
        $already = array_filter($ladder, static fn (NoShow $noShow): bool => $noShow->registration->no_show_excused_at !== null);
        if ($already === [] && $counted !== []) {
            $done = $this->excuses->excuse($counted[count($counted) - 1]->registration, ActedBy::person($context->admin()), self::EXCUSE_REASON);
            if ($done instanceof Refusal) {
                throw new \LogicException('A sample no-show was not excused: '.$done->devMessage);
            }
            $made++;
        }

        return $made;
    }

    /**
     * Register each of the six who has not missed as many classes as they are to for a class, as the
     * sample admin at no charge; a person a check refuses, or the class's seats, is passed over.
     *
     * @param  SampleContext  $context  The load.
     * @param  string  $key  The class: `row:step`.
     */
    private function register(SampleContext $context, string $key): int
    {
        $class = $context->events[$key] ?? null;
        if ($class === null) {
            return 0;
        }
        $reason = SampleSetWords::REASONS['registeredByPhone'];
        $made = 0;
        foreach (self::PEOPLE as $purpose => $number) {
            $person = $context->people[$number] ?? null;
            if ($person === null || (new Registration)->newQuery()->where('person_id', $person->id)->where('reason', $reason)->whereNull('canceled_at')->count() >= self::MISSED[$purpose]) {
                continue;
            }
            $result = $this->registrations->register(new RegistrationAsk($class, $person, [], $context->admin(), adminReason: $reason, withoutCharge: true, pricingLevelIds: [$this->repository->rulesOf($class)->first()->id]));
            if (! $result instanceof Refusal) {
                $made += count($result->registrations);
            }
        }

        return $made;
    }

    /**
     * The person whose warning is to show as acknowledged acknowledges it, where it is not yet.
     *
     * @param  SampleContext  $context  The load.
     * @return int 1 where it was acknowledged now, otherwise 0.
     */
    private function acknowledged(SampleContext $context): int
    {
        $person = $context->people[self::PEOPLE['acknowledged']] ?? null;
        $warning = $person === null ? null : $this->ladder->findWarning($person);
        if ($person === null || $warning === null) {
            return 0;
        }
        $done = $this->acknowledgments->acknowledge($warning->registration, $person);
        if ($done instanceof Refusal) {
            throw new \LogicException('A sample warning refused its acknowledgment: '.$done->devMessage);
        }

        return 1;
    }

    /**
     * `waiting` and `blocked` each appeal the no-show their block is for, where it is not appealed yet and
     * appeals of it are open; the sample admin declines the appeal of `blocked`.
     *
     * @param  SampleContext  $context  The load.
     * @return int How many appeals were made or declined.
     */
    private function appealed(SampleContext $context): int
    {
        $made = 0;
        foreach (['waiting' => false, 'blocked' => true] as $purpose => $declined) {
            $person = $context->people[self::PEOPLE[$purpose]] ?? null;
            $block = $person === null ? null : (new RegistrationBlock)->newQuery()->where('person_id', $person->id)->where('state', '<>', RegistrationBlockState::Withdrawn->value)->orderByDesc('id')->first();
            if ($block === null || (new NoShowAppeal)->newQuery()->where('event_registration_id', $block->event_registration_id)->exists()) {
                continue;
            }
            $appeal = $this->appeals->appeal((new Registration)->newQuery()->whereKey($block->event_registration_id)->firstOrFail(), self::APPEAL_REASON);
            if ($appeal instanceof Refusal) {
                continue;
            }
            $made++;
            if ($declined) {
                $done = $this->appeals->decline($appeal, ActedBy::person($context->admin()), self::APPEAL_DECLINE_REASON);
                if ($done instanceof Refusal) {
                    throw new \LogicException('A sample appeal was not declined: '.$done->devMessage);
                }
                $made++;
            }
        }

        return $made;
    }

    /**
     * The six of the load, in the order {@see PEOPLE} names them.
     *
     * @param  SampleContext  $context  The load.
     * @return list<Person>
     */
    private static function people(SampleContext $context): array
    {
        $people = [];
        foreach (self::PEOPLE as $number) {
            if (isset($context->people[$number])) {
                $people[] = $context->people[$number];
            }
        }

        return $people;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\SettingsReader;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventSeatsStanding;
use App\Enums\Registrations\PrerequisiteCancelReason;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Registrations\Registration;
use App\Services\Events\EventDays;
use App\Services\Events\EventRepository;
use App\Services\Events\EventSeats;
use App\Services\Events\EventTermsReader;
use App\Support\Events\PricingLevelDetails;
use App\Support\Registrations\PrerequisiteNotPassed;
use App\Support\Registrations\PrerequisiteWindow;
use App\Support\Registrations\RegistrationSettings;
use Carbon\CarbonImmutable;

/**
 * The one decider of the window a person has to register for another class when a prerequisite class was not
 * passed (docs/design.md CERT-5): for each later registration whose earlier class's attendance was submitted
 * without its person's completion ({@see CertificationsOnTheWay::notPassed()}), the window ends the setting
 * `prerequisiteRegisterWindowHours` after that submission. It stands while the later class starts after it
 * ends, it has not ended, and for each certification missed a class is open now that gives it in time: a
 * class of the granting course, published, registered for here, open for registration, with a seat left,
 * whose last meeting ends no later than the later class's first starts. Otherwise the registration is due to
 * be canceled: at once where the later class starts within the window or no such class is open, and at the
 * window's end where none was registered for. A seat in such a class, registered for in the window, gives
 * what was missed, so the registration is no longer one. Worked out each time it is asked, and never stored
 * (P6): the job that cancels, the notice and the task list all ask it.
 */
final readonly class PrerequisiteWindows
{
    /**
     * @param  CertificationsOnTheWay  $onItsWay  Which registrations had a prerequisite class not passed.
     * @param  EventRepository  $events  The classes' meetings and rules.
     * @param  EventSeats  $seats  Whether a class has a seat left.
     * @param  EventTermsReader  $terms  When a class's registration closes.
     * @param  SettingsReader  $settings  How long the window is.
     * @param  EventDays  $days  The moment now.
     */
    public function __construct(
        private CertificationsOnTheWay $onItsWay,
        private EventRepository $events,
        private EventSeats $seats,
        private EventTermsReader $terms,
        private SettingsReader $settings,
        private EventDays $days,
    ) {}

    /**
     * How each of some registrations stands, of those whose prerequisite class was not passed, read in a
     * fixed number of statements however many are asked about.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, PrerequisiteWindow> By the registration's row key; one whose prerequisite class was not
     *                                        missed, or that is canceled or whose class has started, is left out.
     */
    public function of(array $registrations): array
    {
        $notPassed = $this->onItsWay->notPassed($registrations);
        if ($notPassed === []) {
            return [];
        }
        $hours = max(0, $this->settings->integer(RegistrationSettings::PREREQUISITE_WINDOW_HOURS));
        $now = $this->days->now();
        $courseKeys = [];
        foreach ($notPassed as $one) {
            foreach ($one->missed as $certification) {
                if ($certification->course_id !== null) {
                    $courseKeys[$certification->course_id] = true;
                }
            }
        }
        $open = $this->openClassesOf(array_keys($courseKeys));
        $windows = [];
        foreach ($notPassed as $key => $one) {
            $endsAt = $one->submittedAt->modify("+{$hours} hours");
            $classes = $this->classesFor($one, $open);
            $laterStart = $one->later->firstStart;
            [$due, $since] = match (true) {
                $laterStart === null || $laterStart <= $endsAt => [PrerequisiteCancelReason::TooSoon, $one->submittedAt],
                $now >= $endsAt => [PrerequisiteCancelReason::WindowPassed, $endsAt],
                $classes === null => [PrerequisiteCancelReason::NoClass, $one->submittedAt],
                default => [null, $endsAt],
            };
            $windows[$key] = new PrerequisiteWindow($one, $endsAt, $classes ?? [], $due, $since);
        }

        return $windows;
    }

    /**
     * Why a registration canceled because its prerequisite class was not passed was canceled, worked out from
     * when it was canceled: too soon where the later class started within the window, the window passed where
     * there was one and it was canceled at or after its end, and no class open otherwise.
     *
     * @param  \DateTimeImmutable  $submittedAt  When the earlier class's attendance was submitted.
     * @param  ?\DateTimeImmutable  $laterStart  When the later class's first meeting starts.
     * @param  \DateTimeImmutable  $canceledAt  When the later registration was canceled.
     */
    public function reasonOf(\DateTimeImmutable $submittedAt, ?\DateTimeImmutable $laterStart, \DateTimeImmutable $canceledAt): PrerequisiteCancelReason
    {
        $hours = max(0, $this->settings->integer(RegistrationSettings::PREREQUISITE_WINDOW_HOURS));
        $endsAt = $submittedAt->modify("+{$hours} hours");

        return match (true) {
            $laterStart === null || $laterStart <= $endsAt => PrerequisiteCancelReason::TooSoon,
            $hours > 0 && $canceledAt >= $endsAt => PrerequisiteCancelReason::WindowPassed,
            default => PrerequisiteCancelReason::NoClass,
        };
    }

    /**
     * The classes open now that give each certification a registration missed in time, the first to start
     * first; null where any certification missed has none.
     *
     * @param  PrerequisiteNotPassed  $one  What was not passed.
     * @param  array<int, list<array{event: Event, start: \DateTimeImmutable, end: \DateTimeImmutable}>>  $open  The classes open now, by their course's row key.
     * @return ?list<Event>
     */
    private function classesFor(PrerequisiteNotPassed $one, array $open): ?array
    {
        $laterStart = $one->later->firstStart;
        $chosen = [];
        foreach ($one->missed as $certification) {
            $fitting = array_values(array_filter($open[$certification->course_id ?? 0] ?? [], static fn (array $class): bool => $laterStart !== null && $class['end'] <= $laterStart && $class['event']->id !== $one->later->event->id));
            if ($fitting === []) {
                return null;
            }
            foreach ($fitting as $class) {
                $chosen[$class['event']->id] = $class;
            }
        }
        usort($chosen, static fn (array $first, array $other): int => [$first['start'], $first['event']->id] <=> [$other['start'], $other['event']->id]);

        return array_map(static fn (array $class): Event => $class['event'], $chosen);
    }

    /**
     * The classes of some courses open for registration now with a seat left, in a fixed number of
     * statements: published, not canceled or private, registered for here, whose first meeting has not
     * started and whose registration has not closed, and that are not full, nor sold out on every level
     * where their seats are limited by levels.
     *
     * @param  list<int>  $courseKeys  The courses' row keys.
     * @return array<int, list<array{event: Event, start: \DateTimeImmutable, end: \DateTimeImmutable}>> By the course's row key.
     */
    private function openClassesOf(array $courseKeys): array
    {
        if ($courseKeys === []) {
            return [];
        }
        $now = $this->days->now();
        $events = array_values(Event::query()->whereIn('course_id', $courseKeys)
            ->whereNull('canceled_at')->whereNotNull('published_at')->where('private', false)
            ->where('registration', EventRegistration::Here->value)
            ->whereIn('id', EventMeeting::query()->select('event_id')->where('starts_at', '>', CarbonImmutable::instance($now)))
            ->orderBy('id')->get()->all());
        if ($events === []) {
            return [];
        }
        $meetings = $this->events->meetingsOf($events);
        $rules = $this->events->rulesOfEach($events);
        $seats = $this->seats->of($events, $rules);
        $soldOut = $this->seats->soldOutLevels($events, $rules);
        $open = [];
        foreach ($events as $event) {
            $own = $meetings[$event->id] ?? [];
            if ($own === [] || $this->events->hasStarted($own) || $seats[$event->id]->standing === EventSeatsStanding::Full) {
                continue;
            }
            $closesAt = $this->terms->termsOf($event, $own)->closesAt;
            if ($closesAt === null || $now >= $closesAt) {
                continue;
            }
            $levelsLeft = array_filter($rules[$event->id]->offered(), static fn (PricingLevelDetails $level): bool => ! in_array($level->key, $soldOut[$event->id] ?? [], true));
            if ($rules[$event->id]->limitedByLevels() && $levelsLeft === []) {
                continue;
            }
            $ends = array_map(static fn (EventMeeting $meeting): \DateTimeImmutable => $meeting->ends_at->toDateTimeImmutable(), $own);
            $open[(int) $event->course_id][] = ['event' => $event, 'start' => $own[0]->starts_at->toDateTimeImmutable(), 'end' => max($ends)];
        }

        return $open;
    }
}

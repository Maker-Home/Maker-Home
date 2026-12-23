<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\SettingsReader;
use App\Enums\Registrations\PrerequisiteCancelReason;
use App\Enums\Sessions\SessionRegistration;
use App\Enums\Sessions\SessionSeatsStatus;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionSeats;
use App\Services\Sessions\SessionTermsReader;
use App\Support\Registrations\PrerequisiteNotPassed;
use App\Support\Registrations\PrerequisiteWindow;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Sessions\PricingLevelDetails;
use Carbon\CarbonImmutable;

/**
 * The one decider of the window a person has to register for another class when a prerequisite class was
 * not passed (CERT-5): for each later registration whose earlier session's attendance was submitted
 * without its person's completion ({@see CertificationsOnTheWay::notPassed()}), the window ends the setting
 * `prerequisiteRegisterWindowHours` after that submission. It stands while the later session starts after it
 * ends, it has not ended, and for each certification missed a class is open now that gives it in time: a
 * class of the granting program, published, registered for here, open for registration, with a seat left,
 * which ends no later than the later session starts. Otherwise the registration is due to
 * be canceled: at once where the later session starts within the window or no such class is open, and at the
 * window's end where none was registered for. A seat in such a class, registered for in the window, gives
 * what was missed, so the registration is none. Worked out each time it is asked, and never stored (P6).
 */
final readonly class PrerequisiteWindows
{
    /**
     * @param  CertificationsOnTheWay  $onItsWay  Which registrations had a prerequisite class not passed.
     * @param  SessionRepository  $sessions  The classes' rules, and whether one has started.
     * @param  SessionSeats  $seats  Whether a class has a seat left.
     * @param  SessionTermsReader  $terms  When a session's registration closes.
     * @param  SettingsReader  $settings  How long the window is.
     * @param  SessionDays  $days  The moment now.
     */
    public function __construct(
        private CertificationsOnTheWay $onItsWay,
        private SessionRepository $sessions,
        private SessionSeats $seats,
        private SessionTermsReader $terms,
        private SettingsReader $settings,
        private SessionDays $days,
    ) {}

    /**
     * How each of some registrations stands, of those whose prerequisite class was not passed, read in a
     * fixed number of statements however many are asked about.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, PrerequisiteWindow> By the registration's row key; one whose prerequisite class was not
     *                                        missed, or that is canceled or whose session has started, is left out.
     */
    public function of(array $registrations): array
    {
        $notPassed = $this->onItsWay->notPassed($registrations);
        if ($notPassed === []) {
            return [];
        }
        $hours = max(0, $this->settings->integer(RegistrationSettings::PREREQUISITE_WINDOW_HOURS));
        $now = $this->days->now();
        $programKeys = [];
        foreach ($notPassed as $one) {
            foreach ($one->missed as $certification) {
                if ($certification->program_id !== null) {
                    $programKeys[$certification->program_id] = true;
                }
            }
        }
        $open = $this->openClassesOf(array_keys($programKeys));
        $windows = [];
        foreach ($notPassed as $key => $one) {
            $endsAt = $one->submittedAt->modify("+{$hours} hours");
            $sessions = $this->classesFor($one, $open);
            $laterStart = $one->later->start;
            [$due, $since] = match (true) {
                $laterStart <= $endsAt => [PrerequisiteCancelReason::TooSoon, $one->submittedAt],
                $now >= $endsAt => [PrerequisiteCancelReason::WindowPassed, $endsAt],
                $sessions === null => [PrerequisiteCancelReason::NoClass, $one->submittedAt],
                default => [null, $endsAt],
            };
            $windows[$key] = new PrerequisiteWindow($one, $endsAt, $sessions ?? [], $due, $since);
        }

        return $windows;
    }

    /**
     * Why a registration canceled because its prerequisite class was not passed was canceled, worked out from
     * when it was canceled: too soon where the later session started within the window, the window passed where
     * there was one and it was canceled at or after its end, and no class open otherwise.
     *
     * @param  \DateTimeImmutable  $submittedAt  When the earlier session's attendance was submitted.
     * @param  \DateTimeImmutable  $laterStart  When the later session starts.
     * @param  \DateTimeImmutable  $canceledAt  When the later registration was canceled.
     */
    public function reasonOf(\DateTimeImmutable $submittedAt, \DateTimeImmutable $laterStart, \DateTimeImmutable $canceledAt): PrerequisiteCancelReason
    {
        $hours = max(0, $this->settings->integer(RegistrationSettings::PREREQUISITE_WINDOW_HOURS));
        $endsAt = $submittedAt->modify("+{$hours} hours");

        return match (true) {
            $laterStart <= $endsAt => PrerequisiteCancelReason::TooSoon,
            $hours > 0 && $canceledAt >= $endsAt => PrerequisiteCancelReason::WindowPassed,
            default => PrerequisiteCancelReason::NoClass,
        };
    }

    /**
     * The classes open now that give each certification a registration missed in time, the first to start
     * first; null where any certification missed has none.
     *
     * @param  PrerequisiteNotPassed  $one  What was not passed.
     * @param  array<int, list<array{session: Session, start: \DateTimeImmutable, end: \DateTimeImmutable}>>  $open
     *                                                                                                               The classes open now, by their program's row key.
     * @return ?list<Session>
     */
    private function classesFor(PrerequisiteNotPassed $one, array $open): ?array
    {
        $laterStart = $one->later->start;
        $chosen = [];
        foreach ($one->missed as $certification) {
            $fitting = array_values(array_filter($open[$certification->program_id ?? 0] ?? [], static fn (array $entry): bool => $entry['end'] <= $laterStart && $entry['session']->id !== $one->later->session->id));
            if ($fitting === []) {
                return null;
            }
            foreach ($fitting as $entry) {
                $chosen[$entry['session']->id] = $entry;
            }
        }
        usort($chosen, static fn (array $first, array $other): int => [$first['start'], $first['session']->id] <=> [$other['start'], $other['session']->id]);

        return array_map(static fn (array $entry): Session => $entry['session'], $chosen);
    }

    /**
     * The classes of some programs open for registration now with a seat left, in a fixed number of
     * statements: published, not canceled or private, registered for here, which has not
     * started and whose registration has not closed, and that are not full, nor sold out on every level
     * where their seats are limited by levels.
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @return array<int, list<array{session: Session, start: \DateTimeImmutable, end: \DateTimeImmutable}>>
     *                                                                                                       By the program's row key.
     */
    private function openClassesOf(array $programKeys): array
    {
        if ($programKeys === []) {
            return [];
        }
        $now = $this->days->now();
        $sessions = array_values(Session::query()->whereIn('program_id', $programKeys)
            ->whereNull('canceled_at')->whereNotNull('published_at')->where('private', false)
            ->whereIn('program_id', Program::query()->select('id')->where('registration', SessionRegistration::Here->value))
            ->where('starts_at', '>', CarbonImmutable::instance($now))
            ->orderBy('id')->get()->all());
        if ($sessions === []) {
            return [];
        }
        $rules = $this->sessions->rulesOfEach($sessions);
        $seats = $this->seats->of($sessions, $rules);
        $soldOut = $this->seats->soldOutLevels($sessions, $rules);
        $open = [];
        foreach ($sessions as $session) {
            if ($this->sessions->hasStarted($session) || $seats[$session->id]->status === SessionSeatsStatus::Full) {
                continue;
            }
            if ($now >= $this->terms->termsOf($session)->closesAt) {
                continue;
            }
            $levelsLeft = array_filter($rules[$session->id]->offered(), static fn (PricingLevelDetails $level): bool => ! in_array($level->key, $soldOut[$session->id] ?? [], true));
            if ($rules[$session->id]->limitedByLevels() && $levelsLeft === []) {
                continue;
            }
            $open[(int) $session->program_id][] = ['session' => $session, 'start' => $session->starts_at->toDateTimeImmutable(), 'end' => $session->ends_at->toDateTimeImmutable()];
        }

        return $open;
    }
}

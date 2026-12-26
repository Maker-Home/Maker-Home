<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\NoShows\NoShows;
use App\Contracts\SettingsReader;
use App\Enums\NoShows\RegistrationBlockDecision;
use App\Enums\Sessions\Attendance;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\People\UnmergedPeople;
use App\Services\Registrations\AttendanceReader;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRules;
use App\Support\Audit\RecordGone;
use App\Support\NoShows\NoShow;
use App\Support\NoShows\NoShowSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The ladder of no-shows (EVT-21), worked out and never stored (P6). A registration is a
 * no-show as attendance says ({@see AttendanceReader}). It counts where it is not excused and its session has
 * a seat limit as read now, or the setting counts one without. Its step is one more than the person's other
 * counted no-shows whose session ended in the window's days before its own class ended: a session ends when it
 * ends, and two that end together are ordered by the registration's key. Step 1 is the
 * warning; step 2 and later call for a block of the days the setting gives that step.
 *
 * Settling a person makes or withdraws their waiting block: a pending block whose no-show does not call
 * for one now is withdrawn, and where none then waits, the no-show that calls for one and has none, its class
 * ended first, gets one, pending, where its session ended inside the window's days before now: an older one
 * still counts toward a later one's step and never gets a block of its own, so a setting changed or an
 * excuse cleared never proposes a block for a class missed long ago. One waits at a time. The ladder writes a block only as pending or
 * withdrawn, and never changes one approved or declined.
 */
final readonly class NoShowLadder implements NoShows
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a person is settled in. Its default connection is asked at each call.
     * @param  UnmergedPeople  $people  Holds the person settled.
     * @param  AttendanceReader  $attendance  Which registrations are no-shows.
     * @param  SessionRules  $rules  Each session's seat limit, as read now.
     * @param  SettingsReader  $settings  The policy's settings.
     * @param  SessionDays  $days  The moment now.
     * @param  NoShowsTable  $table  Whether the no-shows' records are there yet.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private UnmergedPeople $people,
        private AttendanceReader $attendance,
        private SessionRules $rules,
        private SettingsReader $settings,
        private SessionDays $days,
        private NoShowsTable $table,
    ) {}

    /**
     * Each no-show of some people, with whether it counts and its step.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, list<NoShow>> By the people's row keys, each in the order their classes ended.
     */
    #[\Override]
    public function getByPerson(array $people): array
    {
        $ladders = [];
        foreach ($people as $person) {
            $ladders[$person->id] = [];
        }
        if ($ladders === [] || ! $this->table->isThere()) {
            return $ladders;
        }
        $registrations = Registration::query()->whereIn('person_id', array_keys($ladders))
            ->whereIn('session_id', Session::query()->whereNotNull('attendance_submitted_at')->select('id'))
            ->orderBy('id')->get()->all();
        $attendance = $this->attendance->of(array_values($registrations));
        $missed = array_values(array_filter($registrations, static fn (Registration $registration): bool => ($attendance[$registration->id] ?? null)?->attendance === Attendance::NoShow));
        if ($missed === []) {
            return $ladders;
        }
        /** @var array<int, Session> $sessions */
        $sessions = Session::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->session_id, $missed))))->get()->keyBy('id')->all();
        $rules = $this->rules->of(array_values($sessions));
        $withoutLimit = $this->settings->boolean(NoShowSettings::COUNTS_WITHOUT_SEAT_LIMIT);
        $window = $this->settings->integer(NoShowSettings::WINDOW_DAYS);
        $ended = [];
        foreach ($sessions as $key => $session) {
            $ended[$key] = $session->ends_at->toDateTimeImmutable();
        }
        /** @var array<int, list<Registration>> $byPerson */
        $byPerson = [];
        foreach ($missed as $registration) {
            $byPerson[$registration->person_id][] = $registration;
        }
        foreach ($byPerson as $personKey => $theirs) {
            usort($theirs, static fn (Registration $one, Registration $other): int => [$ended[$one->session_id], $one->id] <=> [$ended[$other->session_id], $other->id]);
            $counted = [];
            foreach ($theirs as $registration) {
                $end = $ended[$registration->session_id];
                $counts = $registration->no_show_excused_at === null && ($withoutLimit || $rules[$registration->session_id]->seats !== null);
                $step = null;
                if ($counts) {
                    $from = $end->modify('-'.$window.' days');
                    $step = 1 + count(array_filter($counted, static fn (\DateTimeImmutable $earlier): bool => $earlier >= $from));
                    $counted[] = $end;
                }
                $ladders[$personKey][] = new NoShow($registration, $end, $counts, $step);
            }
        }

        return $ladders;
    }

    /**
     * The person's latest counted no-show at step 1 that is not acknowledged; null for none.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function findWarning(Person $person): ?NoShow
    {
        $warnings = array_values(array_filter($this->getByPerson([$person])[$person->id], static fn (NoShow $noShow): bool => $noShow->step === 1 && $noShow->registration->no_show_acknowledged_at === null));

        return $warnings === [] ? null : $warnings[count($warnings) - 1];
    }

    /**
     * Make or withdraw the person's waiting block, in one transaction, the person held first. Nothing is
     * done while the migration of the no-shows' records is pending.
     *
     * @param  Person  $person  The person.
     *
     * @throws RecordGone When the person was merged into another.
     */
    public function settle(Person $person): void
    {
        if (! $this->table->isThere()) {
            return;
        }
        $this->connections->connection()->transaction(function () use ($person): void {
            $this->people->hold($person);
            $ladder = $this->getByPerson([$person])[$person->id];
            $calling = [];
            foreach ($ladder as $noShow) {
                if ($noShow->callsForBlock()) {
                    $calling[$noShow->registration->id] = $noShow;
                }
            }
            $blocks = RegistrationBlock::query()->where('person_id', $person->id)->where('state', '<>', RegistrationBlockDecision::Withdrawn->value)->orderBy('id')->lockForUpdate()->get()->all();
            $waiting = false;
            $taken = [];
            foreach ($blocks as $block) {
                if ($block->state === RegistrationBlockDecision::Pending && ! isset($calling[$block->registration_id])) {
                    $block->state = RegistrationBlockDecision::Withdrawn;
                    $block->decided_at = CarbonImmutable::instance($this->days->now());
                    $block->save();

                    continue;
                }
                $waiting = $waiting || $block->state === RegistrationBlockDecision::Pending;
                $taken[$block->registration_id] = true;
            }
            if ($waiting) {
                return;
            }
            $recent = CarbonImmutable::instance($this->days->now())->modify('-'.$this->settings->integer(NoShowSettings::WINDOW_DAYS).' days');
            foreach ($calling as $key => $noShow) {
                if (! isset($taken[$key]) && $noShow->sessionEndedAt >= $recent) {
                    (new RegistrationBlock([
                        'person_id' => $person->id,
                        'registration_id' => $key,
                        'state' => RegistrationBlockDecision::Pending,
                    ]))->save();

                    return;
                }
            }
        });
    }
}

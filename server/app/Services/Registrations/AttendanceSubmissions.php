<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Certifications\ClassCertifications;
use App\Contracts\HookAnnouncer;
use App\Contracts\Sessions\SessionEnding;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Sessions\RegistrationState;
use App\Jobs\NoShows\SettleNoShows;
use App\Jobs\Registrations\CancelPrerequisitesNotPassedNow;
use App\Jobs\Registrations\SendRegistrationNotice;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRepository;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Submitting a session's attendance (docs/design.md EVT-10, CERT-3, POR-12): one act, from its start, that
 * stores its moment on the event and, in the same transaction, gives effect to each
 * completion marked on a registration confirmed and checked in ({@see Completions::takeEffect()}).
 * Each later registration that rested on the class and needs a certification its person was not marked as
 * having earned there is told of its window to register for another class, by a job pushed in the same
 * transaction, and the job that cancels those with no window is pushed beside it (CERT-5), and so is the settling
 * of each no-show's ladder (EVT-21). A repeat changes
 * nothing. Attendance is not submitted while a person marked completed does not meet a requirement of a
 * certification the class's program grants, as when a requirement was added after the mark: the refusal names each such registration the caller is given, as the roster
 * gives them, and nothing is submitted, so nobody is completed without what they earned (CERT-15). A
 * person paying for a seat with a walk-in code holds nothing up (EVT-40): their checkout is not
 * finished afterwards, and a charge ordered before that settles afterwards confirms a seat that is no
 * no-show ({@see AttendanceReader}).
 * Submitting ends the class: what is recorded of that is the class times' own, asked in the same
 * transaction ({@see SessionEnding}), and a submission that is refused records none of it. It announces
 * `session.attendanceSubmitted` in the same transaction, once, since a repeat changes nothing (EVT-47). The
 * session's row is taken for update, so two at once submit once, and a mark, which takes it
 * for share, waits for the submission or the submission for it.
 */
final readonly class AttendanceSubmissions
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction it runs in. Its default connection is asked at each call.
     * @param  SessionDays  $days  The moment now.
     * @param  Completions  $completions  Gives effect to each completion.
     * @param  CertificationsOnTheWay  $onItsWay  The later registrations that rested on the class and need what was not earned there.
     * @param  Dispatcher  $jobs  Pushes the notice to each of them, and the settling of the no-shows' ladder.
     * @param  ClassCertifications  $certifications  Which people completed still lack a requirement of a certification the program grants.
     * @param  RosterAuthorization  $authorization  Which registrations the caller is given, as the roster gives them.
     * @param  SessionEnding  $ending  Records what ends with the class.
     * @param  HookAnnouncer  $hooks  Announces that it was submitted.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private SessionDays $days,
        private Completions $completions,
        private CertificationsOnTheWay $onItsWay,
        private Dispatcher $jobs,
        private ClassCertifications $certifications,
        private RosterAuthorization $authorization,
        private SessionEnding $ending,
        private HookAnnouncer $hooks,
    ) {}

    /**
     * Submit a session's attendance.
     *
     * @param  Session  $session  The session the path names.
     * @param  ActedBy  $by  Who submits it: a person, or an integration key.
     * @param  ?Caller  $caller  Who is calling, given the registrations a refusal names as the roster gives
     *                           them; null where nobody calls through the API, and each is named.
     * @return Session|Refusal The event as it now stands, or a refusal: `sessionCanceled`; `sessionNotStarted`;
     *                         `requirementsNotMet` naming each registration marked completed whose person
     *                         does not meet a requirement of a certification the class's program grants.
     */
    public function submit(Session $session, ActedBy $by, ?Caller $caller = null): Session|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($session, $by, $caller): Session|Refusal {
            $locked = Session::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            if ($locked->attendance_submitted_at !== null) {
                return $locked;
            }
            if ($locked->canceled_at !== null) {
                return SessionRepository::canceled();
            }
            $now = $this->days->now();
            if ($locked->starts_at > $now) {
                return new Refusal(RefusalCode::SessionNotStarted, 'This class has not started, so its attendance is not submitted yet.', 'The event has not started.');
            }
            // Only a registration checked in completes, whatever its mark says.
            $completed = Registration::query()->where('session_id', $locked->id)->whereNotNull('completed_at')
                ->whereExists(static function (QueryBuilder $checkIns): void {
                    $checkIns->from('check_ins')->whereColumn('check_ins.registration_id', 'registrations.id')->whereNotNull('check_ins.checked_in_at');
                })->orderBy('id')->get()->all();
            $lacking = $this->lacking($locked, array_values($completed));
            if ($lacking !== []) {
                return $this->requirementsNotMet($caller, $locked, $lacking);
            }
            $locked->attendance_submitted_at = CarbonImmutable::instance($now);
            $locked->save();
            $this->hooks->announce(HookName::SessionAttendanceSubmitted, ['sessionId' => $locked->public_id]);
            $this->jobs->dispatch(new SettleNoShows($locked->public_id));
            $this->ending->recordEnding($locked, $now);
            $earned = $this->completions->earnedOf(array_values(array_map(static fn (Registration $registration): int => $registration->id, $completed)));
            foreach ($completed as $registration) {
                if ($registration->state() === RegistrationState::Confirmed) {
                    $this->completions->takeEffect($registration, $locked, $earned[$registration->id] ?? [], $by);
                }
            }
            $notEarned = $this->onItsWay->notEarnedAt($locked);
            foreach ($notEarned as [$later, $earlier]) {
                $this->jobs->dispatch(new SendRegistrationNotice(RegistrationNotices::NOT_EARNED, $later->public_id, $earlier->public_id));
            }
            if ($notEarned !== []) {
                $this->jobs->dispatch(new CancelPrerequisitesNotPassedNow);
            }

            return $locked;
        });
    }

    /**
     * The registrations marked completed and confirmed whose person does not meet a requirement of a
     * certification the class's program grants, read for them all at once.
     *
     * @param  Session  $session  The class.
     * @param  list<Registration>  $completed  Its registrations marked completed and checked in.
     * @return list<Registration> In the order given.
     */
    private function lacking(Session $session, array $completed): array
    {
        $confirmed = array_values(array_filter($completed, static fn (Registration $registration): bool => $registration->state() === RegistrationState::Confirmed));
        if ($confirmed === []) {
            return [];
        }
        $lacking = array_flip($this->certifications->listLackingRequirements($session->program_id, array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $confirmed)))));

        return array_values(array_filter($confirmed, static fn (Registration $registration): bool => isset($lacking[$registration->person_id])));
    }

    /**
     * The refusal of a submission for want of requirements, naming each registration the caller is given,
     * with its person, as the roster names them. Its words speak of one person or of several as it names
     * them, so they tell nothing of a registration the caller is not given.
     *
     * @param  ?Caller  $caller  Who is calling; null for nobody through the API, given each.
     * @param  Session  $session  The class.
     * @param  non-empty-list<Registration>  $lacking  The registrations whose person lacks a requirement.
     */
    private function requirementsNotMet(?Caller $caller, Session $session, array $lacking): Refusal
    {
        $shown = $caller === null ? $lacking : $this->authorization->shown($caller, $session, $lacking);
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $shown))))->get()->keyBy('id');
        $named = [];
        foreach ($shown as $registration) {
            $person = $people->get($registration->person_id);
            if ($person instanceof Person) {
                $named[] = ['id' => $registration->public_id, 'person' => ['id' => $person->public_id, 'name' => $person->display_name]];
            }
        }

        return new Refusal(
            RefusalCode::RequirementsNotMet,
            count($named) === 1
                ? 'You can\'t submit attendance while a person marked completed is missing what this class\'s certification requires. Clear the mark, or ask an admin.'
                : 'You can\'t submit attendance while people marked completed are missing what this class\'s certification requires. Clear the marks, or ask an admin.',
            'The class\'s program grants a certification whose requirements the person of a registration marked completed does not meet.',
            registrations: $named,
        );
    }
}

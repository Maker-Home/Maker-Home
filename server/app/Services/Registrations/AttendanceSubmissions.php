<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Certifications\ClassCertifications;
use App\Contracts\EventGround\ClassEnding;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\EventGround\RegistrationState;
use App\Jobs\Registrations\SendRegistrationNotice;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Submitting a class's attendance (docs/design.md EVT-10, CERT-3, POR-12): one act, from the start of its
 * last meeting, that stores its moment on the event and, in the same transaction, gives effect to each
 * completion marked on a registration confirmed and checked in at a meeting ({@see Completions::takeEffect()}).
 * Each later registration that rested on the class and needs a certification its person was not marked as
 * having earned there is told so, by a job pushed in the same transaction (CERT-5). A repeat changes
 * nothing. Attendance is not submitted while a person marked completed in a class whose course grants a
 * certification that requires an identity check has no check on record, as when the certification came to
 * require one after the mark: the refusal names each such registration the caller is given, as the roster
 * gives them, and nothing is submitted, so nobody is completed without what they earned (CERT-15). Nor is
 * it submitted while a person is paying for a seat with an event walk-in code (EVT-40), so a charge
 * ordered before the submission settles into a seat the instructor can still check in.
 * Submitting ends the class: what is recorded of that is the class times' own, asked in the same
 * transaction ({@see ClassEnding}), and a submission that is refused records none of it. The
 * event's row is taken for update, so two at once submit once, and a mark, which takes it
 * for share, waits for the submission or the submission for it.
 */
final readonly class AttendanceSubmissions
{
    /**
     * @param  ConnectionInterface  $database  The transaction it runs in.
     * @param  EventDays  $days  The moment now.
     * @param  Completions  $completions  Gives effect to each completion.
     * @param  CertificationsOnTheWay  $onItsWay  The later registrations that rested on the class and need what was not earned there.
     * @param  Dispatcher  $jobs  Pushes the notice to each of them.
     * @param  ClassCertifications  $certifications  The identity check step of each person completed.
     * @param  RosterReach  $reach  Which registrations the caller is given, as the roster gives them.
     * @param  ClassEnding  $ending  Records what ends with the class.
     * @param  EventWalkInCodes  $walkInCodes  Whether a person is paying for a seat with one of the event's walk-in codes.
     */
    public function __construct(
        private ConnectionInterface $database,
        private EventDays $days,
        private Completions $completions,
        private CertificationsOnTheWay $onItsWay,
        private Dispatcher $jobs,
        private ClassCertifications $certifications,
        private RosterReach $reach,
        private ClassEnding $ending,
        private EventWalkInCodes $walkInCodes,
    ) {}

    /**
     * Submit an event's attendance.
     *
     * @param  Event  $event  The event the path names.
     * @param  Person  $by  Who submits it.
     * @param  ?Caller  $caller  Who is calling, given the registrations a refusal names as the roster gives
     *                           them; null where nobody calls through the API, and each is named.
     * @return Event|Refusal The event as it now stands, or a refusal: `eventCanceled`; `lastMeetingNotStarted`;
     *                       `paymentUnderWay` while a person is paying for a seat with a walk-in code;
     *                       `identityCheckNeeded` naming each registration marked completed whose person's
     *                       identity check is not on record.
     */
    public function submit(Event $event, Person $by, ?Caller $caller = null): Event|Refusal
    {
        return $this->database->transaction(function () use ($event, $by, $caller): Event|Refusal {
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($locked->attendance_submitted_at !== null) {
                return $locked;
            }
            if ($locked->canceled_at !== null) {
                return EventBook::canceled();
            }
            $now = $this->days->now();
            $lastStart = EventMeeting::query()->where('event_id', $locked->id)->max('starts_at');
            if (! is_string($lastStart) || new \DateTimeImmutable($lastStart) > $now) {
                return new Refusal(RefusalCode::LastMeetingNotStarted, 'The last meeting of this class has not started, so its attendance is not submitted yet.', 'The event\'s last meeting has not started.');
            }
            // Asked under the event's lock, which registering with a code takes too.
            if ($this->walkInCodes->payingAt($locked)) {
                return new Refusal(RefusalCode::PaymentUnderWay, 'You can\'t submit attendance while a person is paying for a walk-in. Try again in a few minutes.', 'A seat at the event is being paid for with an event walk-in code.');
            }
            // Only a registration checked in at a meeting completes, whatever its mark says.
            $completed = Registration::query()->where('event_id', $locked->id)->whereNotNull('completed_at')
                ->whereExists(static function (QueryBuilder $checkIns): void {
                    $checkIns->from('event_check_ins')->whereColumn('event_check_ins.event_registration_id', 'event_registrations.id')->whereNotNull('event_check_ins.checked_in_at');
                })->orderBy('id')->get()->all();
            $unchecked = $this->unchecked($locked, array_values($completed));
            if ($unchecked !== []) {
                return $this->identityCheckNeeded($caller, $locked, $unchecked);
            }
            $locked->attendance_submitted_at = CarbonImmutable::instance($now);
            $locked->save();
            $this->ending->ending($locked, $now);
            $earned = $this->completions->earnedOf(array_values(array_map(static fn (Registration $registration): int => $registration->id, $completed)));
            foreach ($completed as $registration) {
                if ($registration->state() === RegistrationState::Confirmed) {
                    $this->completions->takeEffect($registration, $locked, $earned[$registration->id] ?? [], $by);
                }
            }
            foreach ($this->onItsWay->notEarnedAt($locked) as [$later, $earlier]) {
                $this->jobs->dispatch(new SendRegistrationNotice(RegistrationNotices::NOT_EARNED, $later->public_id, $earlier->public_id));
            }

            return $locked;
        });
    }

    /**
     * The registrations marked completed and confirmed whose person's identity check is still needed, in
     * a class whose course grants a certification that requires one, read for them all at once.
     *
     * @param  Event  $event  The class.
     * @param  list<Registration>  $completed  Its registrations marked completed and checked in.
     * @return list<Registration> In the order given.
     */
    private function unchecked(Event $event, array $completed): array
    {
        $confirmed = array_values(array_filter($completed, static fn (Registration $registration): bool => $registration->state() === RegistrationState::Confirmed));
        if ($confirmed === [] || $event->course_id === null) {
            return [];
        }
        $steps = $this->certifications->identityCheckSteps($event->course_id, array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $confirmed))));
        if ($steps === null) {
            return [];
        }

        return array_values(array_filter($confirmed, static fn (Registration $registration): bool => ($steps[$registration->person_id] ?? null)?->needed === true));
    }

    /**
     * The refusal of a submission for want of identity checks, naming each registration the caller is
     * given, with its person, as the roster names them.
     *
     * @param  ?Caller  $caller  Who is calling; null for nobody through the API, given each.
     * @param  Event  $event  The class.
     * @param  non-empty-list<Registration>  $unchecked  The registrations whose person's check is needed.
     */
    private function identityCheckNeeded(?Caller $caller, Event $event, array $unchecked): Refusal
    {
        $shown = $caller === null ? $unchecked : $this->reach->shown($caller, $event, $unchecked);
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $shown))))->get()->keyBy('id');
        $named = [];
        foreach ($shown as $registration) {
            $person = $people->get($registration->person_id);
            if ($person instanceof Person) {
                $named[] = ['id' => $registration->public_id, 'person' => ['id' => $person->public_id, 'name' => $person->name]];
            }
        }

        return new Refusal(
            RefusalCode::IdentityCheckNeeded,
            count($unchecked) === 1
                ? 'A person marked as completed has no ID check on record. Record their ID check, or clear the mark, before submitting attendance.'
                : 'Some people marked as completed have no ID check on record. Record their ID checks, or clear the marks, before submitting attendance.',
            'The class\'s course grants a certification that requires an identity check, and a registration marked completed has none on record for its person.',
            registrations: $named,
        );
    }
}

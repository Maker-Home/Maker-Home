<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Certifications\ClassCertifications;
use App\Contracts\EventGround\ClassEnding;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\EventGround\RegistrationState;
use App\Jobs\NoShows\SettleNoShows;
use App\Jobs\Registrations\SendRegistrationNotice;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Submitting a class's attendance (docs/design.md EVT-10, CERT-3, POR-12): one act, from the start of its
 * last meeting, that stores its moment on the event and, in the same transaction, gives effect to each
 * completion marked on a registration confirmed and checked in at a meeting ({@see Completions::takeEffect()}).
 * Each later registration that rested on the class and needs a certification its person was not marked as
 * having earned there is told so, by a job pushed in the same transaction (CERT-5), and so is the settling
 * of each no-show's ladder (EVT-21). A repeat changes
 * nothing. Attendance is not submitted while a person marked completed in a class whose course grants a
 * certification that requires an identity check has no check on record, as when the certification came to
 * require one after the mark: the refusal names each such registration the caller is given, as the roster
 * gives them, and nothing is submitted, so nobody is completed without what they earned (CERT-15). A
 * person paying for a seat with an event walk-in code holds nothing up (EVT-40): their checkout is not
 * finished afterwards, and a charge ordered before that settles afterwards confirms a seat that is no
 * no-show ({@see AttendanceReader}).
 * Submitting ends the class: what is recorded of that is the class times' own, asked in the same
 * transaction ({@see ClassEnding}), and a submission that is refused records none of it. The
 * event's row is taken for update, so two at once submit once, and a mark, which takes it
 * for share, waits for the submission or the submission for it.
 */
final readonly class AttendanceSubmissions
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction it runs in. Its default connection is asked at each call.
     * @param  EventDays  $days  The moment now.
     * @param  Completions  $completions  Gives effect to each completion.
     * @param  CertificationsOnTheWay  $onItsWay  The later registrations that rested on the class and need what was not earned there.
     * @param  Dispatcher  $jobs  Pushes the notice to each of them, and the settling of the no-shows' ladder.
     * @param  ClassCertifications  $certifications  Which people completed still lack the identity check a certification needs.
     * @param  RosterReach  $reach  Which registrations the caller is given, as the roster gives them.
     * @param  ClassEnding  $ending  Records what ends with the class.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private EventDays $days,
        private Completions $completions,
        private CertificationsOnTheWay $onItsWay,
        private Dispatcher $jobs,
        private ClassCertifications $certifications,
        private RosterReach $reach,
        private ClassEnding $ending,
    ) {}

    /**
     * Submit an event's attendance.
     *
     * @param  Event  $event  The event the path names.
     * @param  ActedBy  $by  Who submits it: a person, or an integration key.
     * @param  ?Caller  $caller  Who is calling, given the registrations a refusal names as the roster gives
     *                           them; null where nobody calls through the API, and each is named.
     * @return Event|Refusal The event as it now stands, or a refusal: `eventCanceled`; `lastMeetingNotStarted`;
     *                       `identityCheckNeeded` naming each registration marked completed whose person's
     *                       identity check is not on record.
     */
    public function submit(Event $event, ActedBy $by, ?Caller $caller = null): Event|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($event, $by, $caller): Event|Refusal {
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
            $this->jobs->dispatch(new SettleNoShows($locked->public_id));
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
        $lacking = array_flip($this->certifications->lackingIdentityCheck($event->course_id, array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $confirmed)))));

        return array_values(array_filter($confirmed, static fn (Registration $registration): bool => isset($lacking[$registration->person_id])));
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
                $named[] = ['id' => $registration->public_id, 'person' => ['id' => $person->public_id, 'name' => $person->display_name]];
            }
        }

        return new Refusal(
            RefusalCode::IdentityCheckNeeded,
            count($unchecked) === 1
                ? 'You can\'t submit attendance while a person marked completed has no ID check on record. Clear the mark, or ask an admin to record the check.'
                : 'You can\'t submit attendance while people marked completed have no ID check on record. Clear the marks, or ask an admin to record the checks.',
            'The class\'s course grants a certification that requires an identity check, and a registration marked completed has none on record for its person.',
            registrations: $named,
        );
    }
}

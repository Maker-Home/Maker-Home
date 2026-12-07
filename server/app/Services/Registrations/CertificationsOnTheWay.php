<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Models\Certifications\Certification;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\EarnedCertification;
use App\Models\Registrations\EventPurchase;
use App\Models\Registrations\Registration;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Courses\CourseCertifications;
use App\Services\Events\EventDays;
use App\Support\Certifications\HoldingRecord;
use App\Support\Registrations\ClassSeat;
use App\Support\Registrations\RestingOn;
use Illuminate\Database\Eloquent\Builder;

/**
 * A certification on its way (docs/design.md CERT-5, EVT-7, EVT-12): a certification a class's course
 * requires counts as held by a person who does not hold it where the person holds a confirmed
 * registration in an earlier class that can still give it to them, a class of the course that grants
 * it, not canceled, whose last meeting ends before the later class's first starts, not passed over for
 * attendance, and whose attendance is not submitted: once it is submitted the certification itself answers. A place on a waitlist is no
 * registration, and a child is judged by their own. What a registration rests on, and what rests on
 * it, is worked out when asked from the records and never stored (P6).
 *
 * A later registration rests on an earlier one where a certification it needs, not held, is given by the
 * earlier one and by no other seat of its person. What rests on a registration goes down a chain: a seat
 * that rests on it, and whatever rests on that in turn.
 *
 * @phpstan-type Standing array{seats: array<int, ClassSeat>, required: array<int, list<Certification>>, held: list<int>, records: list<HoldingRecord>}
 */
final readonly class CertificationsOnTheWay
{
    /**
     * @param  CourseCertifications  $certifications  What a course requires, and what a person lacks of it.
     * @param  CertificationHoldings  $holdings  Which a person holds that count.
     * @param  EventDays  $days  The moment now.
     * @param  EventWalkInCodeColumns  $walkInColumns  Whether a registration and a purchase name their event walk-in code yet.
     */
    public function __construct(
        private CourseCertifications $certifications,
        private CertificationHoldings $holdings,
        private EventDays $days,
        private EventWalkInCodeColumns $walkInColumns,
    ) {}

    /**
     * What a class's course requires that a person neither holds nor has on its way, by name: asked
     * where a seat is given. The earlier registrations that give what is on its way are taken for share
     * where asked, so a cancel of one waits for the seat that rests on it, and then sees it.
     *
     * @param  Event  $event  The later class.
     * @param  Person  $person  The person, judged by their own registrations alone.
     * @param  bool  $lock  Whether to take the earlier registrations that give it for share.
     * @return list<Certification>
     */
    public function missingFor(Event $event, Person $person, bool $lock = false): array
    {
        return $this->missingForEach([$event], $person, $lock)[$event->id];
    }

    /**
     * What each of some classes' courses requires that a person neither holds nor has on its way, as
     * {@see missingFor()} answers it for one, read for them all at once in statements that do not grow with
     * them: what the courses require and which of it the person holds, their seats in the classes that
     * grant any of it, and when each class first meets. A seat in a class of another course gives nothing a
     * course requires, so the seats of every granting course read at once answer each class as its own did.
     *
     * @param  list<Event>  $events  The later classes; a general event requires nothing.
     * @param  Person  $person  The person, judged by their own registrations alone.
     * @param  bool  $lock  Whether to take the earlier registrations that give it for share.
     * @return array<int, list<Certification>> By the events' row keys, every event given among them.
     */
    public function missingForEach(array $events, Person $person, bool $lock = false): array
    {
        return $this->missingForEachOf($events, [$person], $lock)[$person->id];
    }

    /**
     * What each of some classes' courses requires that each of some people neither holds nor has on its
     * way, as {@see missingForEach()} answers it for one person, read for them all at once in statements
     * that grow with neither: each person is judged by their own holdings and their own seats alone.
     *
     * @param  list<Event>  $events  The later classes; a general event requires nothing.
     * @param  list<Person>  $people  The people.
     * @param  bool  $lock  Whether to take the earlier registrations that give it for share.
     * @return array<int, array<int, list<Certification>>> By the person's row key, then by the event's,
     *                                                     every person and every event given among them.
     */
    public function missingForEachOf(array $events, array $people, bool $lock = false): array
    {
        $none = array_fill_keys(array_map(static fn (Event $event): int => $event->id, $events), []);
        $lackedBy = $this->certifications->missingOfEachFor(array_values(array_unique(array_filter(array_map(static fn (Event $event): ?int => $event->course_id, $events)))), $people);
        $missing = [];
        $lacking = [];
        $givers = [];
        foreach ($people as $person) {
            $missing[$person->id] = $none;
            foreach ($events as $event) {
                if ($event->course_id !== null && isset($lackedBy[$person->id][$event->course_id])) {
                    $lacking[$person->id][$event->id] = $event;
                    $missing[$person->id][$event->id] = $lackedBy[$person->id][$event->course_id];
                    foreach ($missing[$person->id][$event->id] as $certification) {
                        if ($certification->course_id !== null) {
                            $givers[$certification->course_id] = true;
                        }
                    }
                }
            }
        }
        if ($givers === []) {
            return $missing;
        }
        $query = $this->registrationsOf(array_keys($lacking))->whereNotNull('confirmed_at')->whereNull('canceled_at')
            ->whereIn('event_id', Event::query()->select('id')->whereIn('course_id', array_keys($givers))->whereNull('canceled_at'));
        if ($lock) {
            $query->sharedLock();
        }
        $seats = $this->seatsOf(array_values($query->get()->all()));
        $firsts = $this->firstStartsOf(array_values(array_unique(array_merge([], ...array_map(array_keys(...), array_values($lacking))))));
        foreach ($lacking as $personKey => $lacks) {
            // A person is judged by their own seats alone.
            $own = array_filter($seats, static fn (ClassSeat $seat): bool => $seat->registration->person_id === $personKey);
            foreach ($lacks as $eventKey => $event) {
                $later = new ClassSeat(new Registration, $event, $firsts[$eventKey] ?? null, null, [], false);
                $missing[$personKey][$eventKey] = array_values(array_filter($missing[$personKey][$eventKey], fn (Certification $certification): bool => $this->giversOf($certification, $later, $own) === []));
            }
        }

        return $missing;
    }

    /**
     * Whether a registration is taken now without a certification its class's course requires, held
     * current or due for renewal: asked once, as it is confirmed. A person's own registration that lacks
     * one is, whether or not a seat in an earlier class still has it on its way, so one confirmed after
     * the seat it was asked on went (a payment under way while the earlier one was canceled) is still
     * one, and the task list judges it by its facts. An admin's registration is one only where a seat has
     * what it lacks on its way: one that lacks it with nothing on its way was made past the requirement.
     * A registration made with an event walk-in code, itself or through its purchase, is answered as an
     * admin's is, since the code lets its person in past the requirement (EVT-40).
     *
     * @param  Registration  $registration  The registration.
     */
    public function takenWithout(Registration $registration): bool
    {
        $event = Event::query()->whereKey($registration->event_id)->first();
        $person = $event?->course_id === null ? null : Person::query()->whereKey($registration->person_id)->first();
        if ($event === null || $event->course_id === null || $person === null || $this->certifications->missingFor($event->course_id, $person) === []) {
            return false;
        }
        if ($registration->reason === null && ! $this->walkedIn($registration)) {
            return true;
        }
        $standing = $this->standingOf($registration->person_id);
        $later = $standing['seats'][$registration->id] ?? null;
        if ($later === null) {
            return false;
        }
        foreach ($this->missingOf($later, $standing) as $certification) {
            if ($this->giversOf($certification, $later, $standing['seats']) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a registration was made with an event walk-in code, itself or through the purchase that made
     * it; false while the columns that name a code are pending, since no code exists then.
     *
     * @param  Registration  $registration  The registration.
     */
    private function walkedIn(Registration $registration): bool
    {
        if (! $this->walkInColumns->areThere()) {
            return false;
        }

        return $registration->event_walk_in_code_id !== null
            || ($registration->purchase_id !== null && EventPurchase::query()->where('purchase_id', $registration->purchase_id)->whereNotNull('event_walk_in_code_id')->exists());
    }

    /**
     * What each of some registrations rests on: for each certification it needs, not held, that is on
     * its way, the earlier registration that gives it, the one whose class ends first. Empty for one
     * canceled, and for one that rests on nothing.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, list<RestingOn>> By the registration's row key.
     */
    public function restsOn(array $registrations): array
    {
        return $this->restsOnIn($registrations, $this->standingsOf($registrations));
    }

    /**
     * What each of some registrations rests on and what rests on it, as {@see restsOn()} and
     * {@see heldUp()} answer them, read once for a whole page in a fixed number of statements.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array{restsOn: array<int, list<RestingOn>>, heldUp: array<int, list<ClassSeat>>} Each by the registration's row key.
     */
    public function restsOnAndHeldUp(array $registrations): array
    {
        $standings = $this->standingsOf($registrations);

        return ['restsOn' => $this->restsOnIn($registrations, $standings), 'heldUp' => $this->heldUpIn($registrations, $standings)];
    }

    /**
     * What each of some registrations rests on, from their people's standings.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @param  array<int, Standing>  $standings  Their people's, by the person's row key.
     * @return array<int, list<RestingOn>> By the registration's row key.
     */
    private function restsOnIn(array $registrations, array $standings): array
    {
        $rests = [];
        foreach ($standings as $personKey => $standing) {
            foreach ($registrations as $registration) {
                if ($registration->person_id !== $personKey) {
                    continue;
                }
                $later = $standing['seats'][$registration->id] ?? null;
                $rests[$registration->id] = [];
                if ($later === null || ! $later->live()) {
                    continue;
                }
                foreach ($this->missingOf($later, $standing) as $certification) {
                    $givers = $this->giversOf($certification, $later, $standing['seats']);
                    if ($givers !== []) {
                        $rests[$registration->id][] = new RestingOn($certification, $givers[0]);
                    }
                }
            }
        }

        return $rests;
    }

    /**
     * What rests on each of some registrations, down the chain: the later registrations of the same
     * person, not canceled, that would no longer have what they need were it canceled, each class's
     * first meeting first. Empty for one canceled, and for one nothing rests on.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, list<ClassSeat>> By the registration's row key.
     */
    public function heldUp(array $registrations): array
    {
        return $this->heldUpIn($registrations, $this->standingsOf($registrations));
    }

    /**
     * What rests on each of some registrations, from their people's standings.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @param  array<int, Standing>  $standings  Their people's, by the person's row key.
     * @return array<int, list<ClassSeat>> By the registration's row key.
     */
    private function heldUpIn(array $registrations, array $standings): array
    {
        $held = [];
        foreach ($standings as $personKey => $standing) {
            foreach ($registrations as $registration) {
                if ($registration->person_id === $personKey) {
                    $held[$registration->id] = $this->chainOf($registration->id, $standing);
                }
            }
        }

        return $held;
    }

    /**
     * The later registrations that rested on a class's registrations and need, now that its attendance
     * is submitted, a certification its person was not marked as having earned there, which they neither
     * hold nor have on its way otherwise: each with the earlier registration it rested on.
     *
     * @param  Event  $event  The class whose attendance was submitted.
     * @return list<array{0: Registration, 1: Registration}> The later registration, then the earlier one.
     */
    public function notEarnedAt(Event $event): array
    {
        if ($event->course_id === null) {
            return [];
        }
        $earlier = array_values(Registration::query()->where('event_id', $event->id)->whereNotNull('confirmed_at')->whereNull('canceled_at')->orderBy('id')->get()->all());
        $found = [];
        foreach ($this->standingsOf($earlier) as $personKey => $standing) {
            foreach ($earlier as $registration) {
                if ($registration->person_id !== $personKey) {
                    continue;
                }
                foreach ($standing['seats'] as $later) {
                    if ($later->live() && $this->missedAt($registration, $later, $standing) !== []) {
                        $found[] = [$later->registration, $registration];
                    }
                }
            }
        }

        return $found;
    }

    /**
     * The certifications a later registration needs that an earlier one would have given but for its
     * attendance submitted without its person marked as having earned them, and that its person neither
     * holds nor has on its way otherwise; empty where none, or where either is canceled.
     *
     * @param  Registration  $later  The later registration.
     * @param  Registration  $earlier  The earlier registration.
     * @return list<Certification>
     */
    public function missedBy(Registration $later, Registration $earlier): array
    {
        if ($later->person_id !== $earlier->person_id) {
            return [];
        }
        $standing = $this->standingOf($later->person_id);
        $seat = $standing['seats'][$later->id] ?? null;

        return $seat === null || ! $seat->live() ? [] : $this->missedAt($earlier, $seat, $standing);
    }

    /**
     * Of some confirmed registrations taken without a certification their class's course requires, those
     * whose person neither holds it nor has it on its way, or no longer has it on its way because the
     * class's first meeting has started: each with since when, the first of the moment what gave it
     * stopped giving it and the class's first meeting starting, and never before it was confirmed. A class
     * whose first meeting has started is judged by the certification as it stood then: one held then,
     * current or due for renewal, or granted since, makes no item, whatever became of it afterwards. Read
     * in a fixed number of statements, however many registrations are asked about.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, \DateTimeImmutable> By the registration's row key; one that is no item is left out.
     */
    public function notEarned(array $registrations): array
    {
        $now = $this->days->now();
        $items = [];
        foreach ($this->standingsOf($registrations) as $personKey => $standing) {
            foreach ($registrations as $registration) {
                $seat = $registration->person_id === $personKey ? ($standing['seats'][$registration->id] ?? null) : null;
                if ($seat === null || ! $seat->live() || $registration->confirmed_at === null) {
                    continue;
                }
                $started = $seat->firstStart !== null && $seat->firstStart <= $now;
                $held = $started && $seat->firstStart !== null
                    ? array_merge($this->holdings->countingAt($standing['records'], $seat->firstStart), $this->holdings->grantedSince($standing['records'], $seat->firstStart))
                    : $standing['held'];
                $since = null;
                foreach ($this->missingOf($seat, $standing, $held) as $certification) {
                    $given = $this->giversOf($certification, $seat, $standing['seats']) !== [];
                    if ($given && ! $started) {
                        continue;
                    }
                    $moments = array_values(array_filter(array_map(static fn (ClassSeat $earlier): ?\DateTimeImmutable => $earlier->lostAt($certification, $seat->event, $seat->firstStart), $standing['seats'])));
                    $candidates = array_values(array_filter([$started ? $seat->firstStart : null, $given || $moments === [] ? null : max($moments)]));
                    $confirmed = $registration->confirmed_at->toDateTimeImmutable();
                    $at = $candidates === [] ? $confirmed : max($confirmed, min($candidates));
                    $since = $since === null || $at < $since ? $at : $since;
                }
                if ($since !== null) {
                    $items[$registration->id] = $since;
                }
            }
        }

        return $items;
    }

    /**
     * The certifications a later seat needs that an earlier registration missed, and that nothing else
     * gives.
     *
     * @param  Registration  $earlier  The earlier registration.
     * @param  ClassSeat  $later  The later seat.
     * @param  Standing  $standing  The person's.
     * @return list<Certification>
     */
    private function missedAt(Registration $earlier, ClassSeat $later, array $standing): array
    {
        $seat = $standing['seats'][$earlier->id] ?? null;
        if ($seat === null) {
            return [];
        }

        return array_values(array_filter($this->missingOf($later, $standing), fn (Certification $certification): bool => $seat->missed($certification, $later->event, $later->firstStart) && $this->giversOf($certification, $later, $standing['seats']) === []));
    }

    /**
     * The chain of registrations that rest on one, each class's first meeting first.
     *
     * @param  int  $registrationKey  The registration's row key.
     * @param  Standing  $standing  Its person's.
     * @return list<ClassSeat>
     */
    private function chainOf(int $registrationKey, array $standing): array
    {
        $first = $standing['seats'][$registrationKey] ?? null;
        if ($first === null || ! $first->live()) {
            return [];
        }
        $gone = [$registrationKey => true];
        do {
            $added = false;
            foreach ($standing['seats'] as $key => $later) {
                if (isset($gone[$key]) || ! $later->live()) {
                    continue;
                }
                foreach ($this->missingOf($later, $standing) as $certification) {
                    $givers = $this->giversOf($certification, $later, $standing['seats']);
                    $left = array_filter($givers, static fn (ClassSeat $giver): bool => ! isset($gone[$giver->registration->id]));
                    if ($givers !== [] && $left === []) {
                        $gone[$key] = true;
                        $added = true;

                        break;
                    }
                }
            }
        } while ($added);
        unset($gone[$registrationKey]);
        $chain = array_map(static fn (int $key): ClassSeat => $standing['seats'][$key], array_keys($gone));
        usort($chain, static fn (ClassSeat $one, ClassSeat $other): int => [$one->firstStart, $one->registration->id] <=> [$other->firstStart, $other->registration->id]);

        return $chain;
    }

    /**
     * What a seat's class's course requires that its person does not hold.
     *
     * @param  ClassSeat  $seat  The seat.
     * @param  Standing  $standing  Its person's.
     * @param  ?list<int>  $held  The certifications counted as held; null for those held now.
     * @return list<Certification>
     */
    private function missingOf(ClassSeat $seat, array $standing, ?array $held = null): array
    {
        $required = $seat->event->course_id === null ? [] : ($standing['required'][$seat->event->course_id] ?? []);
        $held ??= $standing['held'];

        return array_values(array_filter($required, static fn (Certification $certification): bool => ! in_array($certification->id, $held, true)));
    }

    /**
     * The seats that give a certification before a later seat's class starts, the one whose class ends
     * first first.
     *
     * @param  Certification  $certification  The certification.
     * @param  ClassSeat  $later  The later seat.
     * @param  array<int, ClassSeat>  $seats  The person's seats.
     * @return list<ClassSeat>
     */
    private function giversOf(Certification $certification, ClassSeat $later, array $seats): array
    {
        $givers = array_values(array_filter($seats, static fn (ClassSeat $seat): bool => $seat->gives($certification, $later->event, $later->firstStart)));
        usort($givers, static fn (ClassSeat $one, ClassSeat $other): int => [$one->lastEnd, $one->registration->id] <=> [$other->lastEnd, $other->registration->id]);

        return $givers;
    }

    /**
     * When each of some classes first meets, the start of the seat a person asks for there, not yet made.
     *
     * @param  list<int>  $eventKeys  The classes' row keys.
     * @return array<int, \DateTimeImmutable> By the class's row key; one with no meeting is left out.
     */
    private function firstStartsOf(array $eventKeys): array
    {
        $firsts = [];
        if ($eventKeys === []) {
            return $firsts;
        }
        foreach (EventMeeting::query()->whereIn('event_id', $eventKeys)->groupBy('event_id')->selectRaw('event_id, min(starts_at) as first_start')->toBase()->get()->all() as $row) {
            $row = (array) $row;
            if (is_string($row['first_start'])) {
                $firsts[(int) $row['event_id']] = new \DateTimeImmutable($row['first_start']);
            }
        }

        return $firsts;
    }

    /**
     * The standing of each person of some registrations, in a fixed number of statements however many
     * people they are of.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, Standing> By the person's row key.
     */
    private function standingsOf(array $registrations): array
    {
        return $this->standingsOfPeople(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $registrations))));
    }

    /**
     * A person's standing.
     *
     * @param  int  $personKey  The person's row key.
     * @return Standing The person's.
     */
    private function standingOf(int $personKey): array
    {
        return $this->standingsOfPeople([$personKey])[$personKey];
    }

    /**
     * Some people's seats, canceled ones among them, what their classes' courses require, their holdings
     * of that with every grant, and which of it they hold now, in a fixed number of statements.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, Standing> By the person's row key, one for each.
     */
    private function standingsOfPeople(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        $seats = $this->seatsOf(array_values($this->registrationsOf($personKeys)->get()->all()));
        $courseKeys = array_values(array_unique(array_filter(array_map(static fn (ClassSeat $seat): ?int => $seat->event->course_id, $seats))));
        $required = $courseKeys === [] ? [] : $this->certifications->requiredOf($courseKeys);
        $keys = array_values(array_unique(array_map(static fn (Certification $certification): int => $certification->id, array_merge([], ...array_values($required)))));
        $records = $this->holdings->recordsOf($personKeys, $keys);
        $now = $this->days->now();
        $seatsOf = [];
        foreach ($seats as $key => $seat) {
            $seatsOf[$seat->registration->person_id][$key] = $seat;
        }
        $standings = [];
        foreach ($personKeys as $personKey) {
            $standings[$personKey] = ['seats' => $seatsOf[$personKey] ?? [], 'required' => $required, 'held' => $this->holdings->countingAt($records[$personKey] ?? [], $now), 'records' => $records[$personKey] ?? []];
        }

        return $standings;
    }

    /**
     * Some people's registrations in classes, oldest first.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return Builder<Registration>
     */
    private function registrationsOf(array $personKeys): Builder
    {
        return Registration::query()->whereIn('person_id', $personKeys)
            ->whereIn('event_id', Event::query()->select('id')->whereNotNull('course_id'))
            ->orderBy('id');
    }

    /**
     * The seats of some registrations, with their events, their meetings, what was earned there and
     * whether their events were passed over for attendance.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, ClassSeat> By the registration's row key.
     */
    private function seatsOf(array $registrations): array
    {
        if ($registrations === []) {
            return [];
        }
        $eventKeys = array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->event_id, $registrations)));
        $events = Event::query()->whereKey($eventKeys)->get()->keyBy('id')->all();
        $first = [];
        $last = [];
        foreach (EventMeeting::query()->whereIn('event_id', $eventKeys)->get(['event_id', 'starts_at', 'ends_at'])->all() as $meeting) {
            $start = $meeting->starts_at->toDateTimeImmutable();
            $end = $meeting->ends_at->toDateTimeImmutable();
            $first[$meeting->event_id] = isset($first[$meeting->event_id]) && $first[$meeting->event_id] < $start ? $first[$meeting->event_id] : $start;
            $last[$meeting->event_id] = isset($last[$meeting->event_id]) && $last[$meeting->event_id] > $end ? $last[$meeting->event_id] : $end;
        }
        $passedOver = AttendanceDueAnnouncements::passedOverOf($eventKeys);
        $earned = [];
        foreach (EarnedCertification::query()->whereIn('event_registration_id', array_map(static fn (Registration $registration): int => $registration->id, $registrations))->get(['event_registration_id', 'certification_id'])->all() as $row) {
            $earned[$row->event_registration_id][] = $row->certification_id;
        }
        $seats = [];
        foreach ($registrations as $registration) {
            $event = $events[$registration->event_id] ?? null;
            if ($event instanceof Event) {
                $seats[$registration->id] = new ClassSeat($registration, $event, $first[$event->id] ?? null, $last[$event->id] ?? null, $earned[$registration->id] ?? [], isset($passedOver[$event->id]));
            }
        }

        return $seats;
    }
}

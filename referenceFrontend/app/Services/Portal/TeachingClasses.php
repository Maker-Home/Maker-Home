<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarEventList;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\CurrentToken;
use App\ApiClient\EventPlaceType;
use App\ApiClient\EventRegistration;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Contracts\PooledReader;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use App\Support\Events\ChangeRequestWords;
use App\Support\Events\GuestWords;
use App\Support\Events\MeetingChoice;
use App\Support\Events\PracticeId;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\TaughtClass;
use Illuminate\Contracts\Routing\UrlGenerator;
use Psr\Clock\ClockInterface;

/**
 * The classes the signed-in person teaches (docs/design.md POR-12, EVT-11), as `listEvents` answers them
 * when asked with the person's own id as `instructorId`: those registered for here and not canceled,
 * today's first, then by the next meeting, then those whose meetings are all over, the latest first.
 *
 * - **The list** reads the widest span the operation takes, back and then ahead: in one call for a person
 *   whose role reads every event, whom the server holds to no most days, and in two, of {@see self::DAYS}
 *   each, for any other, or where the one call is refused. It keeps a class while
 *   a meeting of it is yet to end or its attendance is not submitted. The server says it is not submitted
 *   by letting the person take its attendance (`yours.mayTakeAttendance`). While the person's second
 *   factor is not live the server lets them take none, and says nothing of a submission, so then a class
 *   over is kept unless the server says it was submitted: its roster then leads them to give the factor.
 *   A class whose instructors' reach has ended, its attendance never submitted, is kept too, as the
 *   server says by `teachingClosedAt`: its line says so, and that an admin submits it (EVT-11), but
 *   where the person may still take its attendance by a role, whose roster it leads to as any admin's.
 * - **Roster in the Utilities card** reads only today: one call, made only for a person who teaches, which
 *   the home asks with its other reads ({@see self::ask()}). It is bound for the request, so the card
 *   reads the call the home asked. The practice class is not counted there.
 * - **The practice class** (EVT-48) is in the list where the server lists it, to a person to whom teaching is
 *   offered, today, marked by its id ({@see PracticeId}); it is kept whatever its meetings and its
 *   attendance, and its line says it is the practice class.
 */
final class TeachingClasses implements PooledReader
{
    /** The most days the server lists events for at once. */
    public const int DAYS = 92;

    /** The most events read for one span. */
    public const int MOST = 200;

    /** @var ?PendingCall<CalendarEventList> The classes on today, asked for; null until they are. */
    private ?PendingCall $todayAsked = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  Who is signed in.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  ClockInterface  $clock  Today.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     * @param  UrlGenerator  $urls  Each class's roster.
     * @param  CurrentPerson  $access  Whether the person's role reads every event, so the server holds the span to no most days.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly PortalPerson $person,
        private readonly OrganizationTime $organization,
        private readonly ClockInterface $clock,
        private readonly RefusalsForPeople $refusals,
        private readonly UrlGenerator $urls,
        private readonly CurrentPerson $access,
    ) {}

    /**
     * Ask, once, for the classes on today, for a person who teaches ({@see self::teaches()}): what Roster
     * in the home's Utilities reads.
     */
    #[\Override]
    public function ask(): void
    {
        $token = $this->person->token();
        if ($token instanceof CurrentToken && $token->teaching) {
            $this->todayCall($token);
        }
    }

    /**
     * Whether the person teaches a class that counts now, as the read of who is calling says, which every
     * portal page reads: Roster in the home's Utilities card reads today's classes only then.
     *
     * @param  PortalPerson  $person  Who is signed in.
     */
    public static function teaches(PortalPerson $person): bool
    {
        $token = $person->token();

        return $token instanceof CurrentToken && $token->teaching;
    }

    /**
     * Whether the person may schedule a class of a course they are an instructor of, as the read of who is
     * calling says: the page of classes then offers Schedule a class (EVT-11).
     *
     * @param  PortalPerson  $person  Who is signed in.
     */
    public static function schedules(PortalPerson $person): bool
    {
        $token = $person->token();

        return $token instanceof CurrentToken && $token->schedulesClasses;
    }

    /**
     * Whether the person is an instructor: one who teaches a class that counts now, or who may schedule
     * one, as the read of who is calling says.
     *
     * @param  PortalPerson  $person  Who is signed in.
     */
    public static function offered(PortalPerson $person): bool
    {
        return self::teaches($person) || self::schedules($person);
    }

    /**
     * The person's list of classes.
     *
     * @return list<TaughtClass>|ShownRefusal
     */
    public function classes(): array|ShownRefusal
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->refusals->forPerson($token ?? PortalRefusals::unreadable(), 'readCurrentToken');
        }
        $now = $this->now();
        $today = $now->setTimezone($this->organization->zone());
        $back = $today->modify('-'.self::DAYS.' days')->format('Y-m-d');
        $ahead = $today->modify('+'.self::DAYS.' days')->format('Y-m-d');
        $listed = null;
        // The admin's list of every event, which its neighbors step through, asks the same permission the server reads every event by.
        if ($this->access->mayCall('readEventNeighbors')) {
            $whole = $this->pool->listEvents($back, $ahead, instructorId: $token->person->id, limit: self::MOST)->answer();
            $listed = $whole instanceof Refusal ? null : $whole->items;
        }
        $listed ??= $this->twoSpans($back, $today, $ahead, $token);
        if ($listed instanceof ShownRefusal) {
            return $listed;
        }
        $events = [];
        foreach ($listed as $event) {
            if (PracticeId::is($event->id) || (self::counts($event) && (MeetingChoice::next($event->meetings, $now) !== null || self::notSubmitted($event, $token) || $event->teachingClosedAt !== null))) {
                $events[$event->id] = $event;
            }
        }

        return $this->ordered(array_values($events), $now);
    }

    /**
     * The classes back and ahead in two calls, each a span the server allows any caller: the days before
     * today, then today and the days after.
     *
     * @param  string  $back  The first day back, `Y-m-d`.
     * @param  \DateTimeImmutable  $today  Today, where the organization is.
     * @param  string  $ahead  The last day ahead, `Y-m-d`.
     * @param  CurrentToken  $token  Who is calling.
     * @return list<CalendarEvent>|ShownRefusal
     */
    private function twoSpans(string $back, \DateTimeImmutable $today, string $ahead, CurrentToken $token): array|ShownRefusal
    {
        $askedBack = $this->pool->listEvents($back, $today->modify('-1 day')->format('Y-m-d'), instructorId: $token->person->id, limit: self::MOST);
        $askedAhead = $this->pool->listEvents($today->format('Y-m-d'), $ahead, instructorId: $token->person->id, limit: self::MOST);
        $before = $askedBack->answer();
        if ($before instanceof Refusal) {
            return $this->refusals->forPerson($before, 'listEvents');
        }
        $after = $askedAhead->answer();
        if ($after instanceof Refusal) {
            return $this->refusals->forPerson($after, 'listEvents');
        }

        return [...$before->items, ...$after->items];
    }

    /**
     * The classes on today, for Roster in the Utilities card of the person's home (POR-22): one call, made
     * only for a person who teaches. Exactly one opens its roster at once; any other number asks which. The
     * practice class is not one of them.
     *
     * @return list<TaughtClass>|ShownRefusal An empty list where the person teaches nothing today.
     */
    public function today(): array|ShownRefusal
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return [];
        }
        $now = $this->now();
        $zone = $this->organization->zone();
        $listed = $this->todayCall($token)->answer();
        if ($listed instanceof Refusal) {
            return $this->refusals->forPerson($listed, 'listEvents');
        }
        $events = array_filter($listed->items, static fn (CalendarEvent $event): bool => ! PracticeId::is($event->id) && self::counts($event) && MeetingChoice::today($event->meetings, $now, $zone) !== null);

        return $this->ordered(array_values($events), $now);
    }

    /**
     * Ask, once, for the classes on today, for a person to whom teaching is offered, so the practice class's id
     * ({@see self::practiceId()}) is read with a page's first reads.
     */
    public function askPractice(): void
    {
        $token = $this->person->token();
        if ($token instanceof CurrentToken && self::offered($this->person)) {
            $this->todayCall($token);
        }
    }

    /**
     * The practice class's id, from the classes on today where the server lists it to the person (EVT-48): where
     * a real class's card offers its guided tour, which runs on the practice class. Null where it is not listed,
     * or the list could not be read.
     */
    public function practiceId(): ?string
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken || ! self::offered($this->person)) {
            return null;
        }
        $listed = $this->todayCall($token)->answer();
        foreach ($listed instanceof Refusal ? [] : $listed->items as $event) {
            if (PracticeId::is($event->id)) {
                return $event->id;
            }
        }

        return null;
    }

    /**
     * The call for the classes on today, added to the pool the first time.
     *
     * @param  CurrentToken  $token  Who is calling.
     * @return PendingCall<CalendarEventList>
     */
    private function todayCall(CurrentToken $token): PendingCall
    {
        $day = $this->now()->setTimezone($this->organization->zone())->format('Y-m-d');

        return $this->todayAsked ??= $this->pool->listEvents($day, $day, instructorId: $token->person->id, limit: self::MOST);
    }

    /**
     * Whether a class counts at all: registered for here, and not canceled.
     *
     * @param  CalendarEvent  $event  The class.
     */
    private static function counts(CalendarEvent $event): bool
    {
        return $event->cancellation === null && $event->registration === EventRegistration::Here;
    }

    /**
     * Whether a class's attendance is not submitted, as far as the server says to this person.
     *
     * @param  CalendarEvent  $event  The class.
     * @param  CurrentToken  $token  Who is calling, and whether their second factor is live.
     */
    private static function notSubmitted(CalendarEvent $event, CurrentToken $token): bool
    {
        if ($event->attendanceSubmittedAt !== null) {
            return false;
        }

        return $event->yours?->mayTakeAttendance === true || ! $token->rolePowersLive;
    }

    /**
     * The classes as the list draws them: today's first, then by the next meeting, then those all over,
     * the latest first.
     *
     * @param  list<CalendarEvent>  $events  The classes.
     * @param  \DateTimeImmutable  $now  Now.
     * @return list<TaughtClass>
     */
    private function ordered(array $events, \DateTimeImmutable $now): array
    {
        $zone = $this->organization->zone();
        $shown = [];
        foreach ($events as $event) {
            $today = MeetingChoice::today($event->meetings, $now, $zone);
            $next = MeetingChoice::next($event->meetings, $now);
            $meeting = $today ?? $next ?? MeetingChoice::last($event->meetings);
            if ($meeting === null) {
                continue;
            }
            $group = $today !== null ? 0 : ($next !== null ? 1 : 2);
            $at = $meeting->startsAt->getTimestamp();
            $shown[] = [[$group, $group === 2 ? -$at : $at, $event->title], $this->line($event, $meeting, $today !== null, $zone)];
        }
        usort($shown, static fn (array $one, array $other): int => $one[0] <=> $other[0]);

        return array_column($shown, 1);
    }

    /**
     * One class as a line draws it.
     *
     * @param  CalendarEvent  $event  The class.
     * @param  CalendarMeeting  $meeting  The meeting shown.
     * @param  bool  $today  Whether it is on today.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    private function line(CalendarEvent $event, CalendarMeeting $meeting, bool $today, \DateTimeZone $zone): TaughtClass
    {
        return new TaughtClass(
            $event->id,
            $event->title,
            $this->urls->route('portal.teaching.class', ['eventId' => $event->id]),
            $meeting->startsAt->setTimezone($zone)->format('D j F, g:i a'),
            self::where($event),
            self::countWords($event->registeredCount, $meeting->checkedInCount, $event->registeredGuestCount, $meeting->guestsCheckedInCount),
            $today,
            $event->pendingChangeRequest === null ? null : ChangeRequestWords::mark($event->pendingChangeRequest->type),
            self::closedWords($event),
            PracticeId::is($event->id),
        );
    }

    /**
     * "This class closed 3 days after it ended. Ask an admin to submit its attendance.", where the server
     * says the class closed to its instructors and the person may not take its attendance; null where
     * it does not, or where they still may, by a role, as any admin does.
     *
     * @param  CalendarEvent  $event  The class.
     */
    private static function closedWords(CalendarEvent $event): ?string
    {
        $last = MeetingChoice::last($event->meetings);
        if ($event->teachingClosedAt === null || $last === null || $event->yours?->mayTakeAttendance === true) {
            return null;
        }
        $days = max(1, (int) round(($event->teachingClosedAt->getTimestamp() - $last->endsAt->getTimestamp()) / 86400));

        return 'This class closed '.$days.' '.($days === 1 ? 'day' : 'days').' after it ended. Ask an admin to submit its attendance.';
    }

    /**
     * "8 registered, 5 checked in", from the counts the server gives; null where it gives none. For a
     * class whose registrations bring guests, "8 registered and 4 guests, 5 checked in and 2 guests".
     *
     * @param  ?int  $registered  How many are registered.
     * @param  ?int  $checkedIn  How many are checked in at the meeting.
     * @param  ?int  $registeredGuests  How many guests the registrations bring.
     * @param  ?int  $guestsCheckedIn  How many guests came with those checked in at the meeting.
     */
    public static function countWords(?int $registered, ?int $checkedIn, ?int $registeredGuests = null, ?int $guestsCheckedIn = null): ?string
    {
        $words = array_filter([
            $registered === null ? null : self::withGuests($registered.' registered', GuestWords::apart($registeredGuests, $registeredGuests)),
            $checkedIn === null ? null : self::withGuests($checkedIn.' checked in', GuestWords::apart($registeredGuests, $guestsCheckedIn)),
        ], static fn (?string $part): bool => $part !== null);

        return $words === [] ? null : implode(', ', $words);
    }

    /**
     * A count's words with its guests after them, where there are any to say.
     *
     * @param  string  $count  "8 registered".
     * @param  ?string  $guests  "4 guests"; null for none to say.
     */
    private static function withGuests(string $count, ?string $guests): string
    {
        return $guests === null ? $count : $count.' and '.$guests;
    }

    /**
     * Where a class is: its area's name, online, or the words of a place elsewhere.
     *
     * @param  CalendarEvent  $event  The class.
     */
    public static function where(CalendarEvent $event): ?string
    {
        $place = $event->place;

        return match (true) {
            $place === null => null,
            $place->type === EventPlaceType::Area => $place->area?->name,
            $place->type === EventPlaceType::Online => 'Online',
            default => $place->words,
        };
    }

    /**
     * Now.
     */
    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now());
    }
}

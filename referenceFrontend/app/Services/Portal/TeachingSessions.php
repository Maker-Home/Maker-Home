<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\Session;
use App\ApiClient\SessionList;
use App\ApiClient\SessionPlaceType;
use App\ApiClient\SessionRegistration;
use App\Contracts\PooledReader;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\TaughtSessionLine;
use App\Support\Sessions\ChangeRequestWords;
use App\Support\Sessions\GuestWords;
use App\Support\Sessions\PracticeId;
use Illuminate\Contracts\Routing\UrlGenerator;
use Psr\Clock\ClockInterface;

/**
 * The classes the signed-in person teaches (docs/design.md POR-12, EVT-11), as `listSessions` answers them
 * when asked with the person's own id as `instructorId`: those registered for here and not canceled,
 * today's first, then by the next to start, then those over, the latest first.
 *
 * - **The list** reads the widest span the operation takes, back and then ahead: in one call for a person
 *   whose role reads every session, whom the server holds to no most days, and in two, of {@see self::DAYS}
 *   each, for any other, or where the one call is refused. It keeps a class while
 *   it is yet to end or its attendance is not submitted. The server says it is not submitted
 *   by letting the person take its attendance (`yours.mayTakeAttendance`). While the person's second
 *   factor is not live the server lets them take none, and says nothing of a submission, so then a class
 *   over is kept unless the server says it was submitted: its roster then leads them to give the factor.
 *   A class whose instructors' reach has ended, its attendance never submitted, is kept too, as the
 *   server says by `teachingClosedAt`: its line says so, and that an admin submits it (EVT-11), but
 *   where the person may still take its attendance by a role. Either way it leads to its card, which says
 *   why it is read-only.
 * - **Roster in the Utilities card** reads only today: one call, made only for a person who teaches, which
 *   the home asks with its other reads ({@see self::ask()}). It is bound for the request, so the card
 *   reads the call the home asked. The practice class is not counted there.
 * - **The practice class** (EVT-48) is in the list where the server lists it, to a person to whom teaching is
 *   offered, today, marked by its id ({@see PracticeId}); it is kept whatever its times and its
 *   attendance, and its line says it is the practice class.
 */
final class TeachingSessions implements PooledReader
{
    /** The most days the server lists sessions for at once. */
    public const int DAYS = 92;

    /** The most sessions read for one span. */
    public const int MOST = 200;

    /** @var ?PendingCall<SessionList> The classes on today, asked for; null until they are. */
    private ?PendingCall $todayAsked = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  Who is signed in.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  ClockInterface  $clock  Today.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     * @param  UrlGenerator  $urls  Each class's roster.
     * @param  CurrentPerson  $access  Whether the person's role reads every session, so the server holds the span to no most days.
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
     * Whether the person may schedule a class of a program they are an instructor of, as the read of who is
     * calling says: the Teaching page then offers Schedule a session (EVT-11).
     *
     * @param  PortalPerson  $person  Who is signed in.
     */
    public static function schedules(PortalPerson $person): bool
    {
        $token = $person->token();

        return $token instanceof CurrentToken && $token->schedulesSessions;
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
     * @return list<TaughtSessionLine>|ShownRefusal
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
        // The admin's list of every session, which its neighbors step through, asks the same permission the server reads every session by.
        if ($this->access->mayCall('readSessionNeighbors')) {
            $whole = $this->pool->listSessions($back, $ahead, instructorId: $token->person->id, limit: self::MOST)->answer();
            $listed = $whole instanceof Refusal ? null : $whole->items;
        }
        $listed ??= $this->twoSpans($back, $today, $ahead, $token);
        if ($listed instanceof ShownRefusal) {
            return $listed;
        }
        $sessions = [];
        foreach ($listed as $session) {
            if (PracticeId::is($session->id) || (self::counts($session) && ($session->endsAt > $now || self::notSubmitted($session, $token) || $session->teachingClosedAt !== null))) {
                $sessions[$session->id] = $session;
            }
        }

        return $this->ordered(array_values($sessions), $now);
    }

    /**
     * The classes back and ahead in two calls, each a span the server allows any caller: the days before
     * today, then today and the days after.
     *
     * @param  string  $back  The first day back, `Y-m-d`.
     * @param  \DateTimeImmutable  $today  Today, where the organization is.
     * @param  string  $ahead  The last day ahead, `Y-m-d`.
     * @param  CurrentToken  $token  Who is calling.
     * @return list<Session>|ShownRefusal
     */
    private function twoSpans(string $back, \DateTimeImmutable $today, string $ahead, CurrentToken $token): array|ShownRefusal
    {
        $askedBack = $this->pool->listSessions($back, $today->modify('-1 day')->format('Y-m-d'), instructorId: $token->person->id, limit: self::MOST);
        $askedAhead = $this->pool->listSessions($today->format('Y-m-d'), $ahead, instructorId: $token->person->id, limit: self::MOST);
        $before = $askedBack->answer();
        if ($before instanceof Refusal) {
            return $this->refusals->forPerson($before, 'listSessions');
        }
        $after = $askedAhead->answer();
        if ($after instanceof Refusal) {
            return $this->refusals->forPerson($after, 'listSessions');
        }

        return [...$before->items, ...$after->items];
    }

    /**
     * The classes on today, for Roster in the Utilities card of the person's home (POR-22): one call, made
     * only for a person who teaches. Exactly one opens its roster at once; any other number asks which. The
     * practice class is not one of them.
     *
     * @return list<TaughtSessionLine>|ShownRefusal An empty list where the person teaches nothing today.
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
            return $this->refusals->forPerson($listed, 'listSessions');
        }
        $sessions = array_filter($listed->items, static fn (Session $session): bool => ! PracticeId::is($session->id) && self::counts($session) && self::onToday($session, $now, $zone));

        return $this->ordered(array_values($sessions), $now);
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
        foreach ($listed instanceof Refusal ? [] : $listed->items as $session) {
            if (PracticeId::is($session->id)) {
                return $session->id;
            }
        }

        return null;
    }

    /**
     * The call for the classes on today, added to the pool the first time.
     *
     * @param  CurrentToken  $token  Who is calling.
     * @return PendingCall<SessionList>
     */
    private function todayCall(CurrentToken $token): PendingCall
    {
        $day = $this->now()->setTimezone($this->organization->zone())->format('Y-m-d');

        return $this->todayAsked ??= $this->pool->listSessions($day, $day, instructorId: $token->person->id, limit: self::MOST);
    }

    /**
     * Whether a class counts at all: registered for here, and not canceled.
     *
     * @param  Session  $session  The class.
     */
    private static function counts(Session $session): bool
    {
        return $session->cancellation === null && $session->registration === SessionRegistration::Here;
    }

    /**
     * Whether a class's attendance is not submitted, as far as the server says to this person.
     *
     * @param  Session  $session  The class.
     * @param  CurrentToken  $token  Who is calling, and whether their second factor is live.
     */
    private static function notSubmitted(Session $session, CurrentToken $token): bool
    {
        if ($session->attendanceSubmittedAt !== null) {
            return false;
        }

        return $session->yours?->mayTakeAttendance === true || ! $token->rolePowersLive;
    }

    /**
     * The classes as the list draws them: today's first, then by the next to start, then those over,
     * the latest first.
     *
     * @param  list<Session>  $sessions  The classes.
     * @param  \DateTimeImmutable  $now  Now.
     * @return list<TaughtSessionLine>
     */
    private function ordered(array $sessions, \DateTimeImmutable $now): array
    {
        $zone = $this->organization->zone();
        $shown = [];
        foreach ($sessions as $session) {
            $today = self::onToday($session, $now, $zone);
            $group = $today ? 0 : ($session->endsAt > $now ? 1 : 2);
            $at = $session->startsAt->getTimestamp();
            $shown[] = [[$group, $group === 2 ? -$at : $at, $session->title], $this->line($session, $today, $zone)];
        }
        usort($shown, static fn (array $one, array $other): int => $one[0] <=> $other[0]);

        return array_column($shown, 1);
    }

    /**
     * One class as a line draws it.
     *
     * @param  Session  $session  The class.
     * @param  bool  $today  Whether it is on today.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    private function line(Session $session, bool $today, \DateTimeZone $zone): TaughtSessionLine
    {
        return new TaughtSessionLine(
            $session->id,
            $session->title,
            $this->urls->route('portal.teaching.session', ['sessionId' => $session->id]),
            $session->startsAt->setTimezone($zone)->format('D j F, g:i a'),
            self::where($session),
            self::countWords($session->registeredCount, $session->checkedInCount, $session->registeredGuestCount, $session->guestsCheckedInCount),
            $today,
            $session->pendingChangeRequest === null ? null : ChangeRequestWords::mark($session->pendingChangeRequest->type),
            self::closedWords($session),
            PracticeId::is($session->id),
        );
    }

    /**
     * Whether the class starts on today, in the organization's time zone.
     *
     * @param  Session  $session  The class.
     * @param  \DateTimeImmutable  $now  Now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function onToday(Session $session, \DateTimeImmutable $now, \DateTimeZone $zone): bool
    {
        return $session->startsAt->setTimezone($zone)->format('Y-m-d') === $now->setTimezone($zone)->format('Y-m-d');
    }

    /**
     * "This class closed 3 days after it ended. Ask an admin to submit its attendance.", where the server
     * says the class closed to its instructors and the person may not take its attendance; null where
     * it does not, or where they still may, by a role, as any admin does.
     *
     * @param  Session  $session  The class.
     */
    private static function closedWords(Session $session): ?string
    {
        if ($session->teachingClosedAt === null || $session->yours?->mayTakeAttendance === true) {
            return null;
        }
        $days = max(1, (int) round(($session->teachingClosedAt->getTimestamp() - $session->endsAt->getTimestamp()) / 86400));

        return 'This class closed '.$days.' '.($days === 1 ? 'day' : 'days').' after it ended. Ask an admin to submit its attendance.';
    }

    /**
     * "8 registered, 5 checked in", from the counts the server gives; null where it gives none. For a
     * class whose registrations bring guests, "8 registered and 4 guests, 5 checked in and 2 guests".
     *
     * @param  ?int  $registered  How many are registered.
     * @param  ?int  $checkedIn  How many are checked in.
     * @param  ?int  $registeredGuests  How many guests the registrations bring.
     * @param  ?int  $guestsCheckedIn  How many guests came with those checked in.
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
     * @param  Session  $session  The class.
     */
    public static function where(Session $session): ?string
    {
        $place = $session->place;

        return match (true) {
            $place === null => null,
            $place->type === SessionPlaceType::Area => $place->area?->name,
            $place->type === SessionPlaceType::Online => 'Online',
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

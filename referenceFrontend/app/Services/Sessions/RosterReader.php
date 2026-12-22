<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\Attendance;
use App\ApiClient\PendingCall;
use App\ApiClient\Reference;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\Registrant;
use App\ApiClient\RegistrantList;
use App\ApiClient\RegistrationMessageWrittenAs;
use App\ApiClient\RegistrationState;
use App\ApiClient\Session;
use App\ApiClient\SessionInclude;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\IncludeStatus;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\PictureUrl;
use App\Support\Sessions\RosterLine;

/**
 * A session's roster (docs/design.md POR-12, EVT-9, EVT-10), for any page that takes
 * attendance: the registrations the server lists (`listSessionRegistrations`), the confirmed ones alone,
 * each with the check-in its row carries, by name; a check-in with no moment of
 * being checked in is a person who arrived and waits to sign what the class asks, each document of
 * which is the registration's own `toSign`. A person waiting, held unpaid or
 * canceled is not on it. The teaching card takes it from the read of the class, whose include `registrations`
 * is its first page, and goes on from its cursor where the roster holds more ({@see self::ofSession()}); any
 * other page reads one page, as large as a list gives, which holds every seat of a class. Nothing is worked out
 * here that the server does not answer.
 */
final readonly class RosterReader
{
    /** How many are read: one page, as large as a list gives. */
    public const int MOST = 200;

    /** What is said in the roster's place while the person's second factor is not live, as the server refuses the list then. */
    public const string SECOND_FACTOR = 'Verify with your second factor to use this role, or set one up on the security page if you have none.';

    /** What is said in the roster's place to a person who may not see it. */
    public const string NOT_PERMITTED = 'You do not have permission to see this class\'s roster.';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     */
    public function __construct(
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The roster's read, asked together with whatever else the page asks before it answers any.
     *
     * @param  string  $sessionId  The session.
     * @return PendingCall<RegistrantList>
     */
    public function ask(string $sessionId): PendingCall
    {
        return $this->pool->listSessionRegistrations($sessionId, null, self::MOST);
    }

    /**
     * The roster.
     *
     * @param  string  $sessionId  The session.
     * @param  ?PendingCall<RegistrantList>  $asked  Its read, asked already ({@see ask()}); null to ask it now.
     * @return list<RosterLine>|ShownRefusal The lines by name; or the server's refusal of the read,
     *                                       `secondFactorNeeded` among them.
     */
    public function lines(string $sessionId, ?PendingCall $asked = null): array|ShownRefusal
    {
        $registrations = ($asked ?? $this->ask($sessionId))->answer();
        if ($registrations instanceof Refusal) {
            return $this->refusals->forPerson($registrations, 'listSessionRegistrations');
        }

        return self::sorted($registrations->items);
    }

    /**
     * The roster as the read of the class gives it in its include `registrations`, with each page after it read
     * from the list's cursor, in turn, where the roster holds more than the first page. Where the include is not
     * given: held back while the person's second factor is not live, which is said as the server refuses the
     * list then, so it leads them to give it again; offered and not given, said as the server could not read it;
     * and otherwise that they may not see the roster.
     *
     * @param  Session  $session  The class, read with the include.
     * @return list<RosterLine>|ShownRefusal The lines by name; or why the roster is not shown.
     */
    public function ofSession(Session $session): array|ShownRefusal
    {
        $page = $session->included?->registrations;
        if ($page === null) {
            return match (IncludeStatus::of($session->includable, $session->includeWaiting, SessionInclude::Registrations)) {
                IncludeStatus::Waiting => new ShownRefusal(RefusalCode::SecondFactorNeeded->value, self::SECOND_FACTOR),
                IncludeStatus::Failed => IncludeStatus::Failed->shown(),
                null => new ShownRefusal(RefusalCode::PermissionMissing->value, self::NOT_PERMITTED),
            };
        }
        $items = $page->items;
        $cursor = $page->nextCursor;
        while ($cursor !== null) {
            $next = $this->pool->listSessionRegistrations($session->id, $cursor, self::MOST)->answer();
            if ($next instanceof Refusal) {
                return $this->refusals->forPerson($next, 'listSessionRegistrations');
            }
            $items = [...$items, ...$next->items];
            $cursor = $next->nextCursor;
        }

        return self::sorted($items);
    }

    /**
     * The confirmed people among some registrations, each a line, by name.
     *
     * @param  list<Registrant>  $registrants  The registrations, as the roster lists them.
     * @return list<RosterLine>
     */
    private static function sorted(array $registrants): array
    {
        $lines = [];
        foreach ($registrants as $registrant) {
            if ($registrant->state === RegistrationState::Confirmed) {
                $lines[] = self::line($registrant);
            }
        }
        usort($lines, static fn (RosterLine $one, RosterLine $other): int => strnatcasecmp($one->name, $other->name));

        return $lines;
    }

    /**
     * One confirmed person on the roster, as the server lists them.
     *
     * @param  string  $sessionId  The session.
     * @param  string  $registrationId  The registration.
     * @return Registrant|ShownRefusal|null The registration; the server's refusal of the read; or null
     *                                      where the roster has no confirmed registration of that id.
     */
    public function registrant(string $sessionId, string $registrationId): Registrant|ShownRefusal|null
    {
        $registrations = $this->pool->listSessionRegistrations($sessionId, null, self::MOST)->answer();
        if ($registrations instanceof Refusal) {
            return $this->refusals->forPerson($registrations, 'listSessionRegistrations');
        }
        foreach ($registrations->items as $registrant) {
            if ($registrant->id === $registrationId && $registrant->state === RegistrationState::Confirmed) {
                return $registrant;
            }
        }

        return null;
    }

    /**
     * One line.
     *
     * @param  Registrant  $registrant  The registration, as the roster lists it, with its check-in.
     */
    private static function line(Registrant $registrant): RosterLine
    {
        $checkIn = $registrant->checkIn;

        return new RosterLine(
            $registrant->id,
            $registrant->person->name,
            $registrant->guestCount,
            $registrant->toSign === [],
            PictureUrl::of($registrant->photoUrl),
            $checkIn?->id,
            $checkIn?->checkedInAt,
            $checkIn !== null && $checkIn->late,
            $checkIn !== null && $checkIn->leftEarly,
            $registrant->noShow,
            $registrant->completedAt !== null,
            $registrant->attendance === Attendance::Attended || $checkIn?->checkedInAt !== null,
            $checkIn !== null && $checkIn->checkedInAt === null,
            array_map(static fn (Reference $certification): string => $certification->name, $registrant->earnedCertifications),
            $checkIn?->guestsPresent,
            $registrant->emailHint,
            $registrant->guardianOnRecord === true,
            $registrant->person->id,
            $registrant->programCompleted,
            $registrant->toSign,
            $checkIn?->etag,
            $registrant->etag,
            $registrant->pricingLevel?->name,
            $registrant->notCompletedAt,
            $registrant->completionNote,
            $registrant->notCompletedBefore,
            $registrant->messageCount,
            $registrant->unreadMessageCount,
            $registrant->lastMessageAt,
            $registrant->lastMessageExcerpt,
            in_array($registrant->lastMessageWrittenAs, [RegistrationMessageWrittenAs::Instructor, RegistrationMessageWrittenAs::Admin], true),
        );
    }
}

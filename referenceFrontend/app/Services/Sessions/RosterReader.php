<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\Attendance;
use App\ApiClient\CheckIn;
use App\ApiClient\CheckInList;
use App\ApiClient\PendingCall;
use App\ApiClient\Reference;
use App\ApiClient\Refusal;
use App\ApiClient\Registrant;
use App\ApiClient\RegistrantList;
use App\ApiClient\RegistrationMessageWrittenAs;
use App\ApiClient\RegistrationState;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\PictureUrl;
use App\Support\Sessions\RosterLine;

/**
 * A session's roster (docs/design.md POR-12, EVT-9, EVT-10), for any page that takes
 * attendance: the registrations the server lists (`listSessionRegistrations`), the confirmed ones alone,
 * each with its check-in (`listSessionCheckIns`), by name; a check-in with no moment of
 * being checked in is a person who arrived and waits to sign what the class asks, each document of
 * which is the registration's own `toSign`. A person waiting, held unpaid or
 * canceled is not on it. One page of each is read, as large as a list gives, which holds every seat of a
 * class. Nothing is worked out here that the server does not answer.
 */
final readonly class RosterReader
{
    /** How many are read: one page, as large as a list gives. */
    public const int MOST = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     */
    public function __construct(
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The roster's two reads, asked together with whatever else the page asks before it answers any.
     *
     * @param  string  $sessionId  The session.
     * @return array{PendingCall<RegistrantList>, PendingCall<CheckInList>}
     */
    public function ask(string $sessionId): array
    {
        return [$this->pool->listSessionRegistrations($sessionId, null, self::MOST), $this->pool->listSessionCheckIns($sessionId, null, self::MOST)];
    }

    /**
     * The roster.
     *
     * @param  string  $sessionId  The session.
     * @param  ?array{PendingCall<RegistrantList>, PendingCall<CheckInList>}  $asked  Its reads, asked already ({@see ask()}); null to ask them now.
     * @return list<RosterLine>|ShownRefusal The lines by name; or the server's refusal of either read,
     *                                       `secondFactorNeeded` among them.
     */
    public function lines(string $sessionId, ?array $asked = null): array|ShownRefusal
    {
        [$askedRegistrations, $askedCheckIns] = $asked ?? $this->ask($sessionId);
        $registrations = $askedRegistrations->answer();
        if ($registrations instanceof Refusal) {
            return $this->refusals->forPerson($registrations, 'listSessionRegistrations');
        }
        $checkIns = $askedCheckIns->answer();
        if ($checkIns instanceof Refusal) {
            return $this->refusals->forPerson($checkIns, 'listSessionCheckIns');
        }
        $byRegistration = [];
        foreach ($checkIns->items as $checkIn) {
            $byRegistration[$checkIn->registrationId] = $checkIn;
        }
        $lines = [];
        foreach ($registrations->items as $registrant) {
            if ($registrant->state === RegistrationState::Confirmed) {
                $lines[] = self::line($registrant, $byRegistration[$registrant->id] ?? null);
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
     * @param  Registrant  $registrant  The registration, as the roster lists it.
     * @param  ?CheckIn  $checkIn  Its check-in; null for none.
     */
    private static function line(Registrant $registrant, ?CheckIn $checkIn): RosterLine
    {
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

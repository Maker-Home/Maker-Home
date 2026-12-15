<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\Authorizer;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Resources\Sessions\SessionLink as SessionLinkResource;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionInstructor;
use App\Models\Sessions\SessionLink;
use App\Services\Registrations\RegistrationReader;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Sessions\SessionLinkInput;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The links a session lists of its own (docs/design.md EVT-11, EVT-15, CNT-1): the one writer and reader of
 * {@see SessionLink} rows, and the one place that says who is given them.
 *
 * A session lists twenty links at most, each a title and a web address, set whole. Whoever manages sessions sets
 * them, and so does an instructor of the session, for that session alone, while their powers over it last, under
 * `events.sessionText.edit`; each session's setting asks that permission of the session itself, so a range of a run is
 * set only where the caller may set every session of it. A canceled session's links stay and are set no more. A
 * setting that changes nothing writes nothing, each row written is in the audit trail, and nothing is announced.
 * A repeat takes the links of the event it copies ({@see carryToRepeats()}); a session started from another takes
 * none, as it takes no instructors; and the links stay when the instructors change, since they are the class's.
 *
 * Who is given them is CNT-1's rule for the people of a class, for one event: a person whose registration for it
 * is confirmed and not canceled, the guardian on record of such a person under 18, the people named to teach it,
 * and a caller who reads every session; once it is canceled, the last alone. Nobody else is, a visitor, a member
 * not registered and every caller with no person among them. Nothing fetches an address.
 */
final readonly class SessionLinks
{
    /** The most links one session lists. */
    public const int MOST = 20;

    /** What a person reads where the session named is one they may not set the links of. */
    public const string NOT_TAUGHT = 'You can\'t change the links of a class you don\'t teach.';

    /** What a person reads where another session of a range is one they may not set the links of. */
    public const string NOT_EVERY_ONE_TAUGHT = 'You don\'t teach every class of this run. Choose This event.';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a setting runs in. Its default connection is asked at each call.
     * @param  Authorizer  $permissions  Whether the caller may set each session's links.
     * @param  ProgramAudiences  $audiences  Whether the caller reads every session.
     * @param  PersonRepository  $people  The person signed in.
     * @param  GuardianshipRepository  $guardianships  The children under 18 of the person signed in.
     * @param  RegistrationReader  $registrations  Which sessions the person, or a child of theirs, is registered for.
     * @param  SessionDays  $days  The moment now.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Authorizer $permissions,
        private ProgramAudiences $audiences,
        private PersonRepository $people,
        private GuardianshipRepository $guardianships,
        private RegistrationReader $registrations,
        private SessionDays $days,
    ) {}

    /**
     * Set a session's links whole for a caller, who must be allowed to set this session's links: the permission is
     * asked of the session as it stands under its lock, and then the links are set as {@see set()} sets them.
     *
     * @param  Caller  $caller  Who sets them.
     * @param  Session  $session  The session.
     * @param  list<SessionLinkInput>  $links  Its links from now, in order, twenty at most.
     * @param  bool  $named  Whether it is the session the call names, rather than another of its range, for the words of a refusal.
     * @return true|Refusal A refusal: `permissionMissing` where the caller may not set this session's links; else
     *                      as {@see set()} refuses.
     */
    public function setBy(Caller $caller, Session $session, array $links, bool $named): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($caller, $session, $links, $named): true|Refusal {
            $locked = Session::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            if ($this->permissions->checkRecord($caller, [Permission::EventsSessionLinkEdit, Permission::EventsSessionLinkMineEdit], $locked) !== true) {
                return new Refusal(
                    RefusalCode::PermissionMissing,
                    $named ? self::NOT_TAUGHT : self::NOT_EVERY_ONE_TAUGHT,
                    'Setting an event\'s links asks the permission '.Permission::EventsSessionLinkEdit->value.' of each event set.',
                    permission: Permission::EventsSessionLinkEdit,
                );
            }

            return $this->set($locked, $links);
        });
    }

    /**
     * Set a session's links whole, in the order sent, under the session's lock: each place kept that is the same,
     * each changed one written over, those past the list removed and the new ones added. It asks no permission:
     * a caller's setting goes through {@see setBy()}.
     *
     * @param  Session  $session  The session.
     * @param  list<SessionLinkInput>  $links  Its links from now, in order, twenty at most.
     * @return true|Refusal A refusal: `sessionCanceled` for a canceled session; `invalidArgument` naming `links` for more
     *                      than twenty.
     */
    public function set(Session $session, array $links): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($session, $links): true|Refusal {
            $locked = Session::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            if ($locked->canceled_at !== null) {
                return SessionRepository::canceled();
            }
            if (count($links) > self::MOST) {
                return StandardRefusals::invalidArgument(['links' => 'An event lists '.self::MOST.' links at most.']);
            }
            $rows = [];
            foreach (SessionLink::query()->where('session_id', $locked->id)->orderBy('position')->get()->all() as $row) {
                $rows[$row->position] = $row;
            }
            foreach ($links as $position => $link) {
                $row = $rows[$position] ?? new SessionLink(['session_id' => $locked->id, 'position' => $position]);
                unset($rows[$position]);
                if ($row->exists && $row->title === $link->title && $row->url === $link->url) {
                    continue;
                }
                $row->title = $link->title;
                $row->url = $link->url;
                $row->save();
            }
            foreach ($rows as $row) {
                $row->delete();
            }

            return true;
        });
    }

    /**
     * Give each session just made the links of the session it copies, in the open transaction: for the repeats of
     * a session, a run's own sessions alone. Each row is in the audit trail.
     *
     * @param  Session  $source  The session copied.
     * @param  list<Session>  $made  The sessions made, none with a link yet.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function carryToRepeats(Session $source, array $made): void
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('Links are carried to new events inside a transaction.');
        }
        $links = SessionLink::query()->where('session_id', $source->id)->orderBy('position')->get()->all();
        foreach ($made as $session) {
            foreach ($links as $link) {
                (new SessionLink(['session_id' => $session->id, 'position' => $link->position, 'title' => $link->title, 'url' => $link->url]))->save();
            }
        }
    }

    /**
     * The links of each of some sessions, in their order, read in one statement for all of them.
     *
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @return array<int, list<SessionLinkResource>> By the sessions' row keys; a session with none is left out.
     */
    public function of(array $sessionKeys): array
    {
        if ($sessionKeys === []) {
            return [];
        }
        $links = [];
        foreach (SessionLink::query()->whereIn('session_id', $sessionKeys)->orderBy('session_id')->orderBy('position')->get()->all() as $row) {
            $links[$row->session_id][] = new SessionLinkResource($row->title, $row->url);
        }

        return $links;
    }

    /**
     * Of some sessions, those whose links the caller is given, in a fixed number of statements for all of them:
     * every one to a caller who reads every session; to a person signed in, each not canceled that they or a child
     * of theirs under 18 is registered for now, or that names them to teach it; none to anybody else.
     *
     * @param  Caller  $caller  Who reads them.
     * @param  list<Session>  $sessions  The sessions.
     * @param  ?bool  $everySession  Whether the caller reads every session, where the read has asked it already; null to ask it here.
     * @param  ?Person  $signedIn  The person signed in, where the read has found them already; null to find them here.
     * @return list<int> The row keys of those given.
     */
    public function givenTo(Caller $caller, array $sessions, ?bool $everySession = null, ?Person $signedIn = null): array
    {
        if ($sessions === [] || $caller->isNobody()) {
            return [];
        }
        if ($everySession ?? $this->audiences->readsEverySession($caller)) {
            return array_map(static fn (Session $session): int => $session->id, $sessions);
        }
        $personId = $caller->signedInPersonId();
        $person = $personId === null ? null : ($signedIn !== null && $signedIn->public_id === $personId->value ? $signedIn : $this->people->find($personId->value));
        $live = array_values(array_map(static fn (Session $session): int => $session->id, array_filter($sessions, static fn (Session $session): bool => $session->canceled_at === null)));
        if (! $person instanceof Person || $live === []) {
            return [];
        }
        $registrants = [$person->id, ...array_map(static fn (Person $child): int => $child->id, $this->guardianships->getChildren($person))];
        $named = array_values(array_map(intval(...), SessionInstructor::query()->where('person_id', $person->id)->whereIn('session_id', $live)->pluck('session_id')->all()));

        return array_values(array_unique([...$named, ...$this->registrations->sessionsRegisteredForAt($registrants, $live, $this->days->now())]));
    }
}

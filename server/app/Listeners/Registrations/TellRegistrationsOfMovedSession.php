<?php

declare(strict_types=1);

namespace App\Listeners\Registrations;

use App\Contracts\Hooks\HookListener;
use App\Enums\Catalogue\HookName;
use App\Jobs\Registrations\SendRegistrationNotice;
use App\Models\Sessions\Session;
use App\Services\Registrations\RegistrationNotices;
use App\Services\Registrations\Registrations;
use App\Services\Sessions\SessionRepository;
use App\Support\Hooks\HookAnnouncement;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Tells the people registered for a session the organization moved (docs/design.md EVT-8, MSG-2; proposal N8
 * of the plan): the registrations part's listener on `session.changed`, for a change of its start, its end, its
 * areas or its place. Each registration not canceled is sent the notice Changed, with the new time and place and the
 * reason. Its words say that it may be canceled for a full refund until the session starts only where its own
 * terms say so, for a registration whose seat was taken before the move, and are asked when the notice is
 * sent: a person who registered after the move is told the new time alone. A change of anything else tells
 * nobody. It runs in a worker; each notice is
 * sent once for one move, so a hook delivered twice tells each person once. A move an import run makes
 * announces no hook, and the run tells the people who registered here through {@see tell()}, as this
 * does, leaving out those whose registrations an import brought, since the source tells its own.
 */
final readonly class TellRegistrationsOfMovedSession implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::SessionChanged;

    /** The fields whose change is a move. */
    private const array MOVES = ['startsAt', 'endsAt', 'areas', 'place'];

    /**
     * @param  SessionRepository  $sessions  Finds the session.
     * @param  Registrations  $registrations  Its registrations.
     * @param  Dispatcher  $jobs  Pushes each notice.
     */
    public function __construct(
        private SessionRepository $sessions,
        private Registrations $registrations,
        private Dispatcher $jobs,
    ) {}

    /**
     * Tell each registration of the move.
     *
     * @param  HookAnnouncement  $hook  The hook; its `sessionId` is the session's public id, and its changed fields say what moved.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        if (array_intersect(self::MOVES, $hook->changedFields) === []) {
            return;
        }
        $sessionId = $hook->ids['sessionId'] ?? null;
        $session = $sessionId === null ? null : $this->sessions->find($sessionId);
        if ($session === null || $session->canceled_at !== null) {
            return;
        }
        $this->tell($session, $hook->hookId->value, []);
    }

    /**
     * Push the notice Changed for each registration not canceled of a session that moved, in the caller's
     * transaction: the queue is the database's, so a move rolled back pushes nothing, and each notice is
     * sent by the worker once the move is committed. A session with no registration costs the one read
     * that finds none. A registration left out is told nothing.
     *
     * @param  Session  $session  The session that moved, not canceled.
     * @param  string  $cause  What tells this move from another of the same session, so that each person is told of it once.
     * @param  list<int>  $leaveOut  The row keys of the registrations not to tell: none for a move made here, and those an import brought for a move a run makes.
     */
    public function tell(Session $session, string $cause, array $leaveOut): void
    {
        foreach ($this->registrations->liveOf($session) as $registration) {
            if (in_array($registration->id, $leaveOut, true)) {
                continue;
            }
            $this->jobs->dispatch(new SendRegistrationNotice(RegistrationNotices::CHANGED, $registration->public_id, $cause));
        }
    }
}

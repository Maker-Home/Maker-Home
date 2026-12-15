<?php

declare(strict_types=1);

namespace App\Listeners\SessionRequests;

use App\Contracts\Hooks\HookListener;
use App\Enums\Catalogue\HookName;
use App\Services\SessionRequests\SessionRequests;
use App\Services\Sessions\SessionRepository;
use App\Support\Hooks\HookAnnouncement;

/**
 * Tells first the people who asked for a program when a session of it is published (docs/design.md EVT-17,
 * D150): the session requests part's listener on `session.published`. Each open request for the program ends
 * as scheduled and its person is sent their notice at once, ahead of every listing. A session of an event, a
 * private one and a session that is not coming end nothing. It runs in a worker, as the system; a request
 * ended already is not ended again, so a hook delivered twice tells each person once.
 */
final readonly class TellSessionRequestsOfPublishedSession implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::SessionPublished;

    /**
     * @param  SessionRepository  $sessions  Finds the class.
     * @param  SessionRequests  $requests  Ends each request.
     */
    public function __construct(
        private SessionRepository $sessions,
        private SessionRequests $requests,
    ) {}

    /**
     * End the program's open requests and tell each person.
     *
     * @param  HookAnnouncement  $hook  The hook; its `sessionId` is the session's public id.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $sessionId = $hook->ids['sessionId'] ?? null;
        $session = $sessionId === null ? null : $this->sessions->find($sessionId);
        if ($session === null) {
            return;
        }
        $this->requests->scheduled($session);
    }
}

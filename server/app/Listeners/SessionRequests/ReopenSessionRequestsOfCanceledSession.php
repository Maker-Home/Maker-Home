<?php

declare(strict_types=1);

namespace App\Listeners\SessionRequests;

use App\Contracts\Hooks\HookListener;
use App\Enums\Catalogue\HookName;
use App\Services\SessionRequests\SessionRequests;
use App\Services\Sessions\SessionRepository;
use App\Support\Hooks\HookAnnouncement;

/**
 * Opens again the session requests a class's publishing ended, when that session is canceled (docs/design.md
 * EVT-17): the session requests part's listener on `session.canceled`. A request whose person has asked for
 * the program again since is left as it is. It runs in a worker, as the system; a request open already is
 * not touched, so a hook delivered twice opens each once.
 */
final readonly class ReopenSessionRequestsOfCanceledSession implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::SessionCanceled;

    /**
     * @param  SessionRepository  $sessions  Finds the class.
     * @param  SessionRequests  $requests  Opens each request again.
     */
    public function __construct(
        private SessionRepository $sessions,
        private SessionRequests $requests,
    ) {}

    /**
     * Open the requests again.
     *
     * @param  HookAnnouncement  $hook  The hook; its `sessionId` is the session's public id.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $sessionId = $hook->ids['sessionId'] ?? null;
        $session = $sessionId === null ? null : $this->sessions->find($sessionId);
        if ($session === null || $session->canceled_at === null) {
            return;
        }
        $this->requests->reopen($session);
    }
}

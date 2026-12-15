<?php

declare(strict_types=1);

namespace App\Listeners\SessionReviews;

use App\Contracts\Hooks\HookListener;
use App\Enums\Catalogue\HookName;
use App\Services\SessionReviews\SessionReviews;
use App\Services\Sessions\SessionRepository;
use App\Support\Hooks\HookAnnouncement;

/**
 * Asks the people checked in at a class for a review once its attendance is handed in (docs/design.md
 * EVT-47): the session reviews part's listener on `session.attendanceSubmitted`. It reads the registrations
 * checked in from the session, since the hook carries the session's id alone, and makes one review for each that
 * has none, so a hook delivered twice asks nobody twice. A class whose program does not ask for reviews asks
 * nothing. It runs in a worker, as the system.
 */
final readonly class AskForSessionReviews implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::SessionAttendanceSubmitted;

    /**
     * @param  SessionRepository  $sessions  Finds the session.
     * @param  SessionReviews  $reviews  Makes the reviews.
     */
    public function __construct(
        private SessionRepository $sessions,
        private SessionReviews $reviews,
    ) {}

    /**
     * Ask for the reviews of the class.
     *
     * @param  HookAnnouncement  $hook  The hook; its `sessionId` is the session's public id.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $sessionId = $hook->ids['sessionId'] ?? null;
        $session = $sessionId === null ? null : $this->sessions->find($sessionId);
        if ($session !== null) {
            $this->reviews->askFor($session);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Support\Admin\Sessions;

use App\ApiClient\Session;
use App\ApiClient\SessionState;

/**
 * What a session's page offers, from the state the API answers and whether it has ended
 * (docs/design.md W-39, W-54, EVT-8, EVT-15; decisions 2, 16, 17 and 25 of the sessions plan). The state
 * is the server's and is never worked out here from the session's moments. It asks no permission: the
 * page draws each action it offers disabled for a person the API does not say may manage sessions.
 *
 * A draft is published, given its times, place and how it repeats on its page, or canceled. A published
 * session is given them too, with a reason where its times or place change, or canceled, and never made
 * private or taken back. A private session is given them, or canceled, and never published. A session that
 * has ended is not given times, published or canceled: its page draws them as text. A canceled session offers nothing: its page shows why. A state a
 * newer server sends that this frontend does not know offers nothing either.
 */
final readonly class SessionActions
{
    /** Whether its facts can be changed. */
    public bool $edit;

    /** Whether it can be published. */
    public bool $publish;

    /** Whether its times, place and how it repeats can be set on its page, a move with a reason for a published session. */
    public bool $times;

    /** Whether it can be canceled. */
    public bool $cancel;

    /** Whether a new session can be started from it. */
    public bool $startFrom;

    /**
     * @param  Session  $session  The session, as readSession answers it.
     */
    public function __construct(Session $session)
    {
        $state = $session->state instanceof SessionState ? $session->state : null;
        $open = $state !== null && $state !== SessionState::Canceled;
        $running = $open && $session->over !== true;
        $this->edit = $open;
        $this->publish = $running && $state === SessionState::Draft;
        $this->times = $running;
        $this->cancel = $running;
        $this->startFrom = $open;
    }

    /**
     * Whether anything is offered at all.
     */
    public function any(): bool
    {
        return $this->edit || $this->publish || $this->times || $this->cancel || $this->startFrom;
    }
}

<?php

declare(strict_types=1);

namespace App\Support\Admin\Closures;

use App\ApiClient\Session;

/**
 * One session in a closure's period, as the closure's pages draw it: the session as listSessions answers it.
 */
final readonly class PeriodSession
{
    /**
     * @param  Session  $session  The session.
     */
    public function __construct(
        public Session $session,
    ) {}

    /**
     * The session's id.
     */
    public function id(): string
    {
        return $this->session->id;
    }

    /**
     * Its title.
     */
    public function title(): string
    {
        return $this->session->title;
    }

    /**
     * Whether it has an instructor on record, whom a closure can ask to decide.
     */
    public function hasInstructor(): bool
    {
        return ($this->session->instructors ?? []) !== [];
    }

    /**
     * How many are registered, or null where the answer does not say.
     */
    public function registered(): ?int
    {
        return $this->session->registeredCount;
    }
}

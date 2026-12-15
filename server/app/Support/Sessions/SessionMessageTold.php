<?php

declare(strict_types=1);

namespace App\Support\Sessions;

/**
 * Who one registration's notices of Message the class go to (docs/design.md EVT-11): its registration, the
 * people told, and the origin of their notices, carried by the job that sends them.
 */
final readonly class SessionMessageTold
{
    /**
     * @param  string  $registrationId  The registration's public id.
     * @param  list<string>  $peopleIds  The public ids of the people told: the person registered and, while they
     *                                   are under 18, their guardians of today, each once, the sender left out.
     * @param  string  $origin  The origin of their notices: the message written into the registration's thread, or,
     *                          where it has none, the send's id and the registration's.
     * @param  bool  $inThread  Whether the message was written into the registration's thread.
     */
    public function __construct(
        public string $registrationId,
        public array $peopleIds,
        public string $origin,
        public bool $inThread,
    ) {}
}

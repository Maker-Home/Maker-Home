<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\PathRecordResolver;
use App\Models\Sessions\Session;

/**
 * Resolves `sessionId` in a path (docs/design.md SEC-10): a session by its public id, in any state. The
 * admins' operations reach it by their permission for every session; the calendar's own code answers a
 * draft and a private session as not found, and a session for members to a caller outside its audience with
 * that audience named.
 */
final readonly class SessionPathResolver implements PathRecordResolver
{
    /**
     * @param  SessionRepository  $repository  The sessions.
     */
    public function __construct(private SessionRepository $repository) {}

    /**
     * The session an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Session
    {
        return $this->repository->find($value);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\PathRecordResolver;
use App\Models\Access\ToolSession;

/**
 * Resolves `toolSessionId` in a path (docs/design.md ACC-8, ACC-9): a tool session by its public id, open
 * or ended. An id that names no session is not found; whether the caller opened it is the operation's to
 * ask, which answers a session another key opened exactly as one that does not exist.
 */
final readonly class ToolSessionPathResolver implements PathRecordResolver
{
    /**
     * @param  ToolSessions  $sessions  The sessions.
     */
    public function __construct(private ToolSessions $sessions) {}

    /**
     * The session an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing: the path names nothing before it.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ToolSession
    {
        return $this->sessions->find($value);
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

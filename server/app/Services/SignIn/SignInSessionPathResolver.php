<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\PathRecordResolver;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;

/**
 * Resolves `signInSessionId` in a path (docs/design.md SEC-10, SEC-21): a browser's live sign-in session
 * of the person the path named before it. A session of anyone else, a personal token's or a link's, one
 * that has ended, like one that never was, is not found.
 */
final readonly class SignInSessionPathResolver implements PathRecordResolver
{
    /**
     * @param  SignInSessionRepository  $sessions  The sessions.
     */
    public function __construct(private SignInSessionRepository $sessions) {}

    /**
     * The session an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it: `personId`, the person.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?SignInSession
    {
        $person = $resolvedBefore['personId'] ?? null;
        if (! $person instanceof Person) {
            return null;
        }
        $session = $this->sessions->findLive($value);

        return $session !== null && $session->person_id === $person->id && $session->isBrowser() ? $session : null;
    }

    /**
     * The record it is a part of: it narrows to the `personId` before it, and answers another's as none.
     */
    #[\Override]
    public function parentParameter(): string
    {
        return 'personId';
    }
}

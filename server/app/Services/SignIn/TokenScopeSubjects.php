<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\Permissions\ScopeSubjects;
use App\Contracts\SignIn\SignInSessions;
use App\Support\Api\Caller;
use App\Support\SignIn\SignInSessionKinds;
use Illuminate\Database\Eloquent\Model;

/**
 * The subject of a caller's scoped token (docs/design.md API-24, SEC-32, SEC-33): the one record the
 * token was issued for, as the rule of its session's kind answers it ({@see SignInSessionKinds}). A link's
 * token was issued for its link's record; a kind whose tokens are issued for no record (a browser's, a
 * personal token's) answers none, and so does a session that is not live. The permission function
 * reaches that record, and what is under it, through the relationship `scopeSubject`.
 */
final readonly class TokenScopeSubjects implements ScopeSubjects
{
    /**
     * @param  SignInSessions  $sessions  Finds the caller's live session.
     * @param  SignInSessionKinds  $kinds  What each kind's tokens were issued for.
     */
    public function __construct(
        private SignInSessions $sessions,
        private SignInSessionKinds $kinds,
    ) {}

    /**
     * The record the caller's token was issued for.
     *
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function subjectOf(Caller $caller): ?Model
    {
        if ($caller->signInSessionId === null) {
            return null;
        }
        $session = $this->sessions->live($caller->signInSessionId->value);

        return $session === null ? null : $this->kinds->ruleOf($session->kind)?->subjectOf($session);
    }
}

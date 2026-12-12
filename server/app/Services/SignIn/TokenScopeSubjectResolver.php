<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\Permissions\ScopeSubjectResolver;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Support\Api\Caller;
use App\Support\SignIn\SignInSessionTypes;
use Illuminate\Database\Eloquent\Model;

/**
 * The subject of a caller's scoped token (docs/design.md API-24, SEC-32, SEC-33): the one record the
 * token was issued for, as the rule of its session's type answers it ({@see SignInSessionTypes}). A link's
 * token was issued for its link's record; a type whose tokens are issued for no record (a browser's, a
 * personal token's) answers none, and so does a session that is not live. The permission function
 * reaches that record, and what is under it, through the relationship `scopeSubject`.
 *
 * The answer is worked out once for each caller and kept only as long as that caller lives, one request
 * or one job, so the answers of one request agree with each other: a link whose act its own request
 * spends, such as an appeal made through the link of a no-show, still reaches its record while that
 * request writes its answer, and reaches nothing from the next request on.
 */
final readonly class TokenScopeSubjectResolver implements ScopeSubjectResolver
{
    /** @var \WeakMap<Caller, array{0: ?Model}> The subject found for each caller still alive. */
    private \WeakMap $kept;

    /**
     * @param  SignInSessionRepository  $sessions  Finds the caller's live session.
     * @param  SignInSessionTypes  $types  What each type's tokens were issued for.
     */
    public function __construct(
        private SignInSessionRepository $sessions,
        private SignInSessionTypes $types,
    ) {
        $this->kept = new \WeakMap;
    }

    /**
     * The record the caller's token was issued for.
     *
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function getSubject(Caller $caller): ?Model
    {
        if ($caller->signInSessionId === null) {
            return null;
        }
        if (! isset($this->kept[$caller])) {
            $session = $this->sessions->findLive($caller->signInSessionId->value);
            $this->kept[$caller] = [$session === null ? null : $this->types->ruleOf($session->type)?->subjectOf($session)];
        }

        return $this->kept[$caller][0];
    }
}

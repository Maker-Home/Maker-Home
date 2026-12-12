<?php

declare(strict_types=1);

namespace Tests\Support\Permissions;

use App\Contracts\Permissions\ScopeSubjectResolver;
use App\Support\Api\Caller;
use Illuminate\Database\Eloquent\Model;

/**
 * The subjects of scoped tokens as a test sets them, by sign-in session: what the sign-in part will
 * answer once it issues links. A token the test gave no subject has none.
 */
final class FixedScopeSubjectResolver implements ScopeSubjectResolver
{
    /** @var array<string, Model> */
    private array $subjects = [];

    /**
     * Say a token, by its sign-in session, was issued for a record.
     *
     * @param  Caller  $caller  A caller with a token.
     * @param  Model  $subject  The record.
     *
     * @throws \LogicException When the caller has no token.
     */
    public function issue(Caller $caller, Model $subject): void
    {
        if ($caller->signInSessionId === null) {
            throw new \LogicException('Only a token is issued for a record.');
        }
        $this->subjects[$caller->signInSessionId->value] = $subject;
    }

    /**
     * The record the test said the caller's token was issued for.
     *
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function getSubject(Caller $caller): ?Model
    {
        return $caller->signInSessionId === null ? null : ($this->subjects[$caller->signInSessionId->value] ?? null);
    }
}

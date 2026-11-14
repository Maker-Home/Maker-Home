<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\Enums\SignIn\SignInSessionKind;

/**
 * The rule of each kind of sign-in session (docs/design.md SEC-21, API-18 to API-20, R56): the one place
 * that says what a kind's tokens carry and what keeps a session of it alive. The sign-in part registers
 * its own kinds, a browser's, a personal token's and a link's, and the part that issues a kind's tokens
 * adds its rule from its own service provider (the hand-over's, for one). A kind with no rule has no live
 * session: its tokens are refused.
 */
final class SignInSessionKinds
{
    /** @var array<string, SessionKindRule> By the kind's value. */
    private array $rules = [];

    /**
     * Register the rule of a kind.
     *
     * @param  SignInSessionKind  $kind  The kind.
     * @param  SessionKindRule  $rule  Its rule.
     *
     * @throws \LogicException When the kind has a rule already.
     */
    public function add(SignInSessionKind $kind, SessionKindRule $rule): void
    {
        if (isset($this->rules[$kind->value])) {
            throw new \LogicException("The kind of sign-in session {$kind->value} has a rule already.");
        }
        $this->rules[$kind->value] = $rule;
    }

    /**
     * The rule of a kind; null where none was registered.
     *
     * @param  SignInSessionKind  $kind  The kind.
     */
    public function ruleOf(SignInSessionKind $kind): ?SessionKindRule
    {
        return $this->rules[$kind->value] ?? null;
    }
}

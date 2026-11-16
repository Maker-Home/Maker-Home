<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\Enums\SignIn\SignInSessionType;

/**
 * The rule of each type of sign-in session (docs/design.md SEC-21, API-18 to API-20, R56): the one place
 * that says what a type's tokens carry and what keeps a session of it alive. The sign-in part registers
 * its own types, a browser's, a personal token's and a link's, and the part that issues a type's tokens
 * adds its rule from its own service provider (the hand-over's, for one). A type with no rule has no live
 * session: its tokens are refused.
 */
final class SignInSessionTypes
{
    /** @var array<string, SessionTypeRule> By the type's value. */
    private array $rules = [];

    /**
     * Register the rule of a type.
     *
     * @param  SignInSessionType  $type  The type.
     * @param  SessionTypeRule  $rule  Its rule.
     *
     * @throws \LogicException When the type has a rule already.
     */
    public function add(SignInSessionType $type, SessionTypeRule $rule): void
    {
        if (isset($this->rules[$type->value])) {
            throw new \LogicException("The type of sign-in session {$type->value} has a rule already.");
        }
        $this->rules[$type->value] = $rule;
    }

    /**
     * The rule of a type; null where none was registered.
     *
     * @param  SignInSessionType  $type  The type.
     */
    public function ruleOf(SignInSessionType $type): ?SessionTypeRule
    {
        return $this->rules[$type->value] ?? null;
    }
}

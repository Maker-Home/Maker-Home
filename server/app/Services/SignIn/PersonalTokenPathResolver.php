<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\PathRecordResolver;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;

/**
 * Resolves `personalTokenId` in a path (docs/design.md SEC-10, API-18): a live personal token of the
 * person the path named before it, as its session. Anyone else's, one revoked or ended, like one that
 * never was, is not found.
 */
final readonly class PersonalTokenPathResolver implements PathRecordResolver
{
    /**
     * @param  PersonalTokenService  $tokens  The personal tokens.
     */
    public function __construct(private PersonalTokenService $tokens) {}

    /**
     * The personal token an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it: `personId`, the person.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?SignInSession
    {
        $person = $resolvedBefore['personId'] ?? null;

        return $person instanceof Person ? $this->tokens->find($person, $value) : null;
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

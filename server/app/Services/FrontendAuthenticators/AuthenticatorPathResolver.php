<?php

declare(strict_types=1);

namespace App\Services\FrontendAuthenticators;

use App\Contracts\PathRecordResolver;
use App\Models\People\Person;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\FrontendAuthenticators\AuthenticatorInPath;

/**
 * Resolves `authenticatorId` in a path (docs/design.md SEC-10, SEC-2): one of the authenticator apps of
 * the person the path named before it. Another person's, one removed, an id of the wrong shape and one
 * that never was are all not found. The app is given as a record of its person ({@see AuthenticatorInPath}).
 */
final readonly class AuthenticatorPathResolver implements PathRecordResolver
{
    /**
     * @param  SecondFactorService  $factors  The person's second factors.
     */
    public function __construct(private SecondFactorService $factors) {}

    /**
     * The app an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The person, under `personId`.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?AuthenticatorInPath
    {
        $person = $resolvedBefore['personId'] ?? null;
        $authenticator = $person instanceof Person ? $this->factors->findAuthenticator($person, $value) : null;

        return $authenticator === null ? null : new AuthenticatorInPath($authenticator);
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

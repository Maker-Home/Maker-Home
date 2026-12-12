<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Contracts\PathRecordResolver;
use App\Models\People\Person;
use App\Models\SecondFactor\Passkey;

/**
 * Resolves `passkeyId` in a path (docs/design.md SEC-10, SEC-2): a passkey or security key of the person
 * the path named before it, whatever address it belongs to, so one of another address can still be
 * removed (R274). Anyone else's, and one removed, like one that never was, is not found.
 */
final readonly class PasskeyPathResolver implements PathRecordResolver
{
    /**
     * @param  SecondFactorService  $factors  The person's second factors.
     */
    public function __construct(private SecondFactorService $factors) {}

    /**
     * The passkey an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it: `personId`, the person.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Passkey
    {
        $person = $resolvedBefore['personId'] ?? null;

        return $person instanceof Person ? $this->factors->findPasskey($person, $value) : null;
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

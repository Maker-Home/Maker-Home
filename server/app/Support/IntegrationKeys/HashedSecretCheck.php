<?php

declare(strict_types=1);

namespace App\Support\IntegrationKeys;

use App\Contracts\IntegrationKeys\KeySecretCheck;

/**
 * Compares a presented secret's SHA-256 hash with a stored one in constant time (docs/design.md API-22),
 * as {@see KeyText::matches()} does.
 */
final readonly class HashedSecretCheck implements KeySecretCheck
{
    /**
     * Whether the secret is the one the hash was made from.
     *
     * @param  KeyText  $presented  The key as presented.
     * @param  string  $storedHash  The stored hash.
     */
    #[\Override]
    public function matches(KeyText $presented, string $storedHash): bool
    {
        return $presented->matches($storedHash);
    }
}

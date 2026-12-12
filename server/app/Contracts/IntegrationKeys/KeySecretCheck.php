<?php

declare(strict_types=1);

namespace App\Contracts\IntegrationKeys;

use App\Support\IntegrationKeys\KeyText;

/**
 * The comparison of a presented key's secret with a stored hash (docs/design.md API-22, SEC-10): the one
 * step of finding a key whose time could tell a stranger something. The key service makes exactly one
 * comparison for every presented text of a key's shape, against the stored hash when its short id names
 * a key and against a hash of the same length when it names none, so a short id that names no key costs
 * the same as one that does. This contract is what lets a test count the comparisons.
 */
interface KeySecretCheck
{
    /**
     * Whether a presented secret is the one a hash was made from, compared in constant time.
     *
     * @param  KeyText  $presented  The key as presented.
     * @param  string  $storedHash  The hash it is compared with: SHA-256 in hexadecimal.
     */
    public function verify(KeyText $presented, string $storedHash): bool;
}

<?php

declare(strict_types=1);

namespace Tests\Support\IntegrationKeys;

use App\Contracts\IntegrationKeys\KeySecretCheck;
use App\Support\IntegrationKeys\KeyText;

/**
 * The real comparison of a key's secret, counting each one and keeping the length of each hash it was
 * compared with, so a test can show that every presented key does the same work.
 */
final class CountingSecretCheck implements KeySecretCheck
{
    /** @var list<int> The length of the stored hash of each comparison, in order. */
    public array $comparedLengths = [];

    /**
     * Compare, and count it.
     *
     * @param  KeyText  $presented  The key as presented.
     * @param  string  $storedHash  The stored hash.
     */
    #[\Override]
    public function matches(KeyText $presented, string $storedHash): bool
    {
        $this->comparedLengths[] = strlen($storedHash);

        return $presented->matches($storedHash);
    }
}

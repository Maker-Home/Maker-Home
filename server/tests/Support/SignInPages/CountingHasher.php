<?php

declare(strict_types=1);

namespace Tests\Support\SignInPages;

use Illuminate\Contracts\Hashing\Hasher;

/**
 * Laravel's hasher, counting the checks it makes (docs/design.md SEC-16): so a test can tell that a
 * password is checked with the same work whether or not the address is on file.
 */
final class CountingHasher implements Hasher
{
    /** How many checks were made. */
    public int $checks = 0;

    /**
     * @param  Hasher  $hasher  The real hasher.
     */
    public function __construct(private readonly Hasher $hasher) {}

    /**
     * What the real hasher says of a hash.
     *
     * @param  string  $hashedValue  The hash.
     * @return array<string, mixed>
     */
    #[\Override]
    public function info(mixed $hashedValue): array
    {
        return $this->hasher->info($hashedValue);
    }

    /**
     * Hash a value with the real hasher.
     *
     * @param  string  $value  The value.
     * @param  array<string, mixed>  $options  The hasher's options.
     */
    #[\Override]
    public function make(mixed $value, array $options = []): string
    {
        return $this->hasher->make($value, $options);
    }

    /**
     * Check a value with the real hasher, and count the check.
     *
     * @param  string  $value  The value.
     * @param  string  $hashedValue  The hash.
     * @param  array<string, mixed>  $options  The hasher's options.
     */
    #[\Override]
    public function check(mixed $value, mixed $hashedValue, array $options = []): bool
    {
        $this->checks++;

        return $this->hasher->check($value, $hashedValue, $options);
    }

    /**
     * Whether the real hasher would hash a value again.
     *
     * @param  string  $hashedValue  The hash.
     * @param  array<string, mixed>  $options  The hasher's options.
     */
    #[\Override]
    public function needsRehash(mixed $hashedValue, array $options = []): bool
    {
        return $this->hasher->needsRehash($hashedValue, $options);
    }
}

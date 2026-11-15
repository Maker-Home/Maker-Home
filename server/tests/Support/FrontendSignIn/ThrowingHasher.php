<?php

declare(strict_types=1);

namespace Tests\Support\FrontendSignIn;

use Illuminate\Contracts\Hashing\Hasher;

/**
 * A hasher that fails when it is asked to check a password, as a broken collaborator would, so that a test
 * can read what an exception reported in the middle of a sign-in carries. Making a hash still works, so a
 * person's password can be set before. The value checked is marked sensitive, as the framework's own
 * hasher marks it, so a trace that keeps arguments hides it here as it would there.
 */
final readonly class ThrowingHasher implements Hasher
{
    /**
     * @param  Hasher  $hasher  The real hasher, for what is not a check.
     */
    public function __construct(private Hasher $hasher) {}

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
     * Fail.
     *
     * @param  string  $value  The value.
     * @param  string  $hashedValue  The hash.
     * @param  array<string, mixed>  $options  The hasher's options.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function check(#[\SensitiveParameter] mixed $value, mixed $hashedValue, array $options = []): bool
    {
        throw new \RuntimeException('The hasher could not be reached.');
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

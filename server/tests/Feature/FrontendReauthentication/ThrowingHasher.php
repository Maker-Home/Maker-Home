<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendReauthentication;

use Illuminate\Contracts\Hashing\Hasher;

/**
 * A hasher that fails when a password is checked, as a collaborator that breaks mid-call does: so a test
 * can read the failure as reported for the password it was handed.
 */
final readonly class ThrowingHasher implements Hasher
{
    /**
     * Nothing is known of a hash.
     *
     * @param  string  $hashedValue  The hash.
     * @return array<string, mixed>
     */
    #[\Override]
    public function info(mixed $hashedValue): array
    {
        return [];
    }

    /**
     * Never called by these tests.
     *
     * @param  string  $value  The value.
     * @param  array<string, mixed>  $options  Nothing.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function make(#[\SensitiveParameter] mixed $value, array $options = []): string
    {
        throw new \RuntimeException('The hasher is broken.');
    }

    /**
     * Fail.
     *
     * @param  string  $value  The password typed.
     * @param  string  $hashedValue  The hash on file.
     * @param  array<string, mixed>  $options  Nothing.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function check(#[\SensitiveParameter] mixed $value, mixed $hashedValue, array $options = []): bool
    {
        throw new \RuntimeException('The hasher is broken.');
    }

    /**
     * Never.
     *
     * @param  string  $hashedValue  The hash.
     * @param  array<string, mixed>  $options  Nothing.
     */
    #[\Override]
    public function needsRehash(mixed $hashedValue, array $options = []): bool
    {
        return false;
    }
}

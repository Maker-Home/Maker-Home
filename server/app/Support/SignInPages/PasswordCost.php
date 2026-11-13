<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

/**
 * What hashing a password costs: Argon2id's memory in kibibytes, its threads and its passes
 * (docs/design.md OPS-18, SEC-20).
 *
 * The full cost is what every environment but a test run hashes at, and what the stand-in hash that a
 * check for nobody is made against was made with (App\Services\SignInPages\Passwords), so the two stay
 * one number. A test run hashes at the lowest cost: the cost is there to slow an attacker who holds
 * stolen hashes, which no test has.
 */
final class PasswordCost
{
    /** @var array{memory: int, threads: int, time: int} The cost everywhere but in a test run. */
    public const array FULL = ['memory' => 65536, 'threads' => 1, 'time' => 4];

    /** @var array{memory: int, threads: int, time: int} The cost in a test run. */
    public const array TEST_RUN = ['memory' => 1024, 'threads' => 1, 'time' => 1];
}

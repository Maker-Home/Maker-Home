<?php

/*
 * Password hashing for the sign-in pages: Argon2id, PHP's own (docs/design.md OPS-18).
 *
 * A test run hashes at the lowest cost the hasher takes. The hasher under test is the same one, and the
 * cost is there to slow an attacker who holds stolen hashes, which no test has: at the full cost a suite
 * that signs hundreds of people in spends most of its time hashing. Everywhere else the cost is the full
 * one, and a test holds both to that.
 */

declare(strict_types=1);

use App\Enums\EnvironmentName;
use App\Support\SignInPages\PasswordCost;

$environment = env('MH_ENVIRONMENT');
$testRun = EnvironmentName::fromVariable(is_string($environment) ? $environment : null) === EnvironmentName::Testing;

return [
    'driver' => 'argon2id',
    'argon' => [...($testRun ? PasswordCost::TEST_RUN : PasswordCost::FULL), 'verify' => true],
    'rehash_on_login' => true,
];

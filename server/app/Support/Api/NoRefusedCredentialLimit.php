<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\RateLimits\RefusedCredentialLimit;

/**
 * The limit on refused credentials until the rate limits part binds its own: nothing is counted, so the
 * credential's own refusal is always the answer.
 */
final readonly class NoRefusedCredentialLimit implements RefusedCredentialLimit
{
    /**
     * No address is past a number.
     *
     * @param  string  $callerAddress  The caller's address.
     */
    #[\Override]
    public function overLimit(string $callerAddress): ?RefusalResponse
    {
        return null;
    }

    /**
     * Count nothing.
     *
     * @param  string  $callerAddress  The caller's address.
     */
    #[\Override]
    public function refusedCredential(string $callerAddress): ?RefusalResponse
    {
        return null;
    }

    /**
     * Count nothing.
     *
     * @param  string  $callerAddress  The caller's address.
     */
    #[\Override]
    public function countUnproven(string $callerAddress): void {}

    /**
     * Take back nothing.
     *
     * @param  string  $callerAddress  The caller's address.
     */
    #[\Override]
    public function takeBack(string $callerAddress): void {}
}

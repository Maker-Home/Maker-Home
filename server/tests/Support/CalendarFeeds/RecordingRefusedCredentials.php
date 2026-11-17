<?php

declare(strict_types=1);

namespace Tests\Support\CalendarFeeds;

use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;

/**
 * A limit of refused credentials that records each count against each address, and answers that an
 * address is over its limit once a test says so.
 */
final class RecordingRefusedCredentials implements RefusedCredentialLimit
{
    /** @var list<string> Each address a refused credential was counted against, in order. */
    public array $refused = [];

    /** Whether every address is over its limit. */
    public bool $over = false;

    /**
     * Over its limit where the test says so.
     *
     * @param  string  $callerAddress  The caller's address.
     */
    #[\Override]
    public function overLimit(string $callerAddress): ?RefusalResponse
    {
        return $this->over ? new RefusalResponse(StandardRefusals::overLimit()) : null;
    }

    /**
     * Record the count.
     *
     * @param  string  $callerAddress  The caller's address.
     */
    #[\Override]
    public function refusedCredential(string $callerAddress): ?RefusalResponse
    {
        $this->refused[] = $callerAddress;

        return $this->overLimit($callerAddress);
    }

    /**
     * Count nothing: no call here is unproven.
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

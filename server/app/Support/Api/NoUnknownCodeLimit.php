<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\RateLimits\UnknownCodeLimit;
use App\Enums\Catalogue\RateLimitClass;

/**
 * The cap on codes that belong to nobody until the rate limits part binds its own: nothing is counted, as
 * no class counts anything until that part defines its limiters.
 */
final readonly class NoUnknownCodeLimit implements UnknownCodeLimit
{
    /**
     * Refuse nothing.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  Caller  $caller  Who scans.
     * @param  string  $message  The words of the refusal, never given.
     */
    #[\Override]
    public function limitUnknownCode(RateLimitClass $class, Caller $caller, string $message): ?RefusalResponse
    {
        return null;
    }

    /**
     * Count nothing.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  Caller  $caller  Who scanned it.
     */
    #[\Override]
    public function countUnknownCode(RateLimitClass $class, Caller $caller): void {}
}

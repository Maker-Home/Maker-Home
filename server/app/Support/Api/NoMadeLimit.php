<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\RateLimits\MadeLimit;
use App\Enums\Catalogue\RateLimitClass;
use App\Support\PublicId;

/**
 * The count of what is made until the rate limits part binds its own: nothing is counted, as no class
 * counts anything until that part defines its limiters.
 */
final readonly class NoMadeLimit implements MadeLimit
{
    /**
     * Count nothing.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  PublicId  $personId  The person.
     */
    #[\Override]
    public function countMade(RateLimitClass $class, PublicId $personId): void {}

    /**
     * Refuse nothing.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  PublicId  $personId  The person.
     */
    #[\Override]
    public function limitMade(RateLimitClass $class, PublicId $personId): ?RefusalResponse
    {
        return null;
    }
}

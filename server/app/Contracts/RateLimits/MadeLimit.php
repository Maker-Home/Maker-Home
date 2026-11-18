<?php

declare(strict_types=1);

namespace App\Contracts\RateLimits;

use App\Enums\Catalogue\RateLimitClass;
use App\Support\PublicId;

/**
 * The count of a rate limit class that counts what its operation makes and not every call
 * ({@see RateLimitClass::countsWhatIsMade()}, docs/design.md EVT-11, SEC-7): the rate limit step asks the
 * limit and counts nothing, and the operation counts here once it has made what it makes. A call refused
 * for any reason makes nothing and is not counted, and a repeat answered from its first answer runs
 * nothing and is not counted again.
 */
interface MadeLimit
{
    /**
     * Count one thing made by a person, once the transaction it was made in commits; nothing where that
     * transaction is rolled back.
     *
     * @param  RateLimitClass  $class  The operation's rate limit class, which counts what is made by the person.
     * @param  PublicId  $personId  The person who made it.
     *
     * @throws \LogicException When the class counts every call.
     */
    public function countMade(RateLimitClass $class, PublicId $personId): void;
}

<?php

declare(strict_types=1);

namespace App\Contracts\RateLimits;

use App\Enums\Catalogue\RateLimitClass;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;

/**
 * The cap on scanned codes that belong to nobody (docs/design.md ACC-25, SEC-7, SEC-28), for a class that
 * caps them ({@see RateLimitClass::capsUnknownCodes()}): a caller who keeps scanning codes nobody holds is
 * capped by the hour and by the day, each a setting. Past either cap the caller's codes that belong to
 * nobody are no longer answered: the call is refused as over the limit, and the refusal is counted as a
 * security event, which reaches the admins' queue at its number. A code that belongs to someone is never
 * asked of here, so it is always answered, whatever the count. A code is never counted by its value. The
 * count is written outside any transaction, so a refused call's rollback takes none with it. The rate
 * limits part binds it; until that part is there, nothing is counted.
 */
interface UnknownCodeLimit
{
    /**
     * Count one scanned code that belongs to nobody against the caller who scanned it: their person, or
     * their key where no person calls.
     *
     * @param  RateLimitClass  $class  The operation's class, which caps codes that belong to nobody.
     * @param  Caller  $caller  Who scanned it.
     * @return ?RefusalResponse The refusal `overLimit`, with `Retry-After`, when the person is past either
     *                          cap, the code not counted; null once it is counted and is answered.
     *
     * @throws \LogicException When the class caps no codes, or the caller is neither a person nor a key.
     */
    public function limitUnknownCode(RateLimitClass $class, Caller $caller): ?RefusalResponse;
}

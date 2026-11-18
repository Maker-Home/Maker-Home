<?php

declare(strict_types=1);

namespace App\Contracts\RateLimits;

use App\Enums\Catalogue\RateLimitClass;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;

/**
 * The cap on scanned codes that belong to nobody (docs/design.md ACC-25, EVT-9, SEC-7, SEC-28), for a
 * class that caps them (RateLimitClass::capsUnknownCodes()): a caller who keeps scanning codes nobody
 * holds is capped by the hour and by the day, each a setting. The cap is asked before a code is looked at
 * ({@see limitUnknownCode()}): past either, every scan of the caller is refused as over the limit, with
 * the time to wait, whoever's code it is, and the refusal is counted as a security event, which reaches
 * the admins' queue at its number. A code found to belong to nobody is counted afterwards
 * ({@see countUnknownCode()}), and the one that reaches a cap is a security event of its own type, which
 * reaches the queue at once. A code is never counted by its value. Each count is written outside any
 * transaction, so a refused call's rollback takes none with it. The rate limits part binds it; until that
 * part is there, nothing is counted.
 */
interface UnknownCodeLimit
{
    /**
     * Whether the caller is past either cap on codes that belong to nobody, asked before a scan, counting
     * nothing.
     *
     * @param  RateLimitClass  $class  The operation's class, which caps codes that belong to nobody.
     * @param  Caller  $caller  Who scans.
     * @param  string  $message  The words of the refusal, which say what the caller can do meanwhile.
     * @return ?RefusalResponse The refusal `overLimit`, with `Retry-After`, past either cap; null under both.
     *
     * @throws \LogicException When the class caps no codes, or the caller is neither a person nor a key.
     */
    public function limitUnknownCode(RateLimitClass $class, Caller $caller, string $message): ?RefusalResponse;

    /**
     * Count one scanned code that belongs to nobody against the caller who scanned it: their person, or
     * their key where no person calls, by the hour and by the day.
     *
     * @param  RateLimitClass  $class  The operation's class, which caps codes that belong to nobody.
     * @param  Caller  $caller  Who scanned it.
     *
     * @throws \LogicException When the class caps no codes, or the caller is neither a person nor a key.
     */
    public function countUnknownCode(RateLimitClass $class, Caller $caller): void;
}
